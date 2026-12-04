<?php

namespace App\Http\Requests;

use App\Models\MonevMg0Evaluation;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreMonevMg0Request extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $scores = $this->input('scores');

        if (is_array($scores)) {
            $normalized = [];
            foreach ($scores as $key => $value) {
                $normalized[$key] = $value === '' ? null : $value;
            }
            $this->merge(['scores' => $normalized]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [
            'mitra_id' => ['required', 'integer', 'exists:mitras,id'],
            'mahasiswa_id' => ['required', 'integer', 'exists:mahasiswas,id'],
            'pendaftaran_mbkm_id' => ['nullable', 'integer', 'exists:pendaftaran_mbkms,id'],
            'periode_akademik_id' => ['nullable', 'integer', 'exists:periode_akademiks,id'],
            'scores' => [
                'present',
                'array',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_array($value)) {
                        return;
                    }

                    $invalidKeys = array_diff(array_keys($value), MonevMg0Evaluation::INDICATOR_CODES);
                    if (! empty($invalidKeys)) {
                        $fail('Kode indikator tidak valid: '.implode(', ', $invalidKeys).'. Hanya kode A1-E5 yang diperbolehkan.');
                    }
                },
            ],
            'temuan_kendala' => ['nullable', 'string', 'max:5000'],
            'rekomendasi_tindak_lanjut' => ['nullable', 'string', 'max:5000'],
        ];

        foreach (MonevMg0Evaluation::INDICATOR_CODES as $code) {
            $rules["scores.{$code}"] = ['nullable', 'integer', 'min:1', 'max:5'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $messages = [
            'mitra_id.required' => 'Mitra magang wajib dipilih.',
            'mitra_id.exists' => 'Data mitra magang tidak ditemukan.',
            'mahasiswa_id.required' => 'Data mahasiswa wajib dipilih.',
            'mahasiswa_id.exists' => 'Data mahasiswa tidak ditemukan.',
            'periode_akademik_id.exists' => 'Periode akademik tidak ditemukan.',
            'scores.present' => 'Data skor indikator wajib disertakan.',
            'scores.array' => 'Format skor indikator harus berupa objek key-value (A1-E5).',
            'temuan_kendala.string' => 'Temuan/kendala harus berupa teks.',
            'temuan_kendala.max' => 'Temuan/kendala maksimal 5000 karakter.',
            'rekomendasi_tindak_lanjut.string' => 'Rekomendasi/tindak lanjut harus berupa teks.',
            'rekomendasi_tindak_lanjut.max' => 'Rekomendasi/tindak lanjut maksimal 5000 karakter.',
        ];

        foreach (MonevMg0Evaluation::INDICATOR_CODES as $code) {
            $messages["scores.{$code}.integer"] = "Skor indikator {$code} harus berupa bilangan bulat antara 1 sampai 5.";
            $messages["scores.{$code}.min"] = "Skor indikator {$code} minimal bernilai 1.";
            $messages["scores.{$code}.max"] = "Skor indikator {$code} maksimal bernilai 5.";
        }

        return $messages;
    }
}
