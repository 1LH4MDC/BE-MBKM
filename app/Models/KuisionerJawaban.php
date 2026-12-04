<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class KuisionerJawaban extends Model
{
    protected $with = [
        'details.pertanyaan.kategoriKategori',
    ];

    protected $fillable = [
        'tahun_ajaran_id',
        'pendaftaran_mbkm_id',
        'mahasiswa_user_id',
        'dpl_user_id',
        'mitra_id',
        'kompensasi_tipe',
        'kompensasi_nominal',
        'saran_masukan',
    ];

    protected $appends = [
        'tahun_ajaran',
        'nama_mitra_snapshot',
        'jawaban_dpl',
        'jawaban_mitra',
        'rata_rata_dpl',
        'rata_rata_mitra',
    ];

    protected $casts = [
        'kompensasi_tipe' => 'array',
    ];

    public function details(): HasMany
    {
        return $this->hasMany(KuisionerJawabanDetail::class, 'kuisioner_jawaban_id');
    }

    public function getJawabanDplAttribute($value = null): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            return json_decode($value, true) ?: [];
        }

        $items = $this->relationLoaded('details') ? $this->details : $this->details()->with('pertanyaan.kategoriKategori')->get();
        $map = [];
        foreach ($items as $d) {
            $target = $d->pertanyaan?->kategoriKategori?->target_evaluasi ?? $d->pertanyaan?->kategoriKategori?->slug;
            if ($target === 'dpl') {
                $map[$d->kuisioner_pertanyaan_id] = (int) $d->skor;
            }
        }

        return $map;
    }

    public function getJawabanMitraAttribute($value = null): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            return json_decode($value, true) ?: [];
        }

        $items = $this->relationLoaded('details') ? $this->details : $this->details()->with('pertanyaan.kategoriKategori')->get();
        $map = [];
        foreach ($items as $d) {
            $target = $d->pertanyaan?->kategoriKategori?->target_evaluasi ?? $d->pertanyaan?->kategoriKategori?->slug;
            if ($target !== 'dpl') {
                $map[$d->kuisioner_pertanyaan_id] = (int) $d->skor;
            }
        }

        return $map;
    }

    public function getRataRataDplAttribute($value = null): float
    {
        if ($value !== null) {
            return (float) $value;
        }

        $scores = array_values($this->jawaban_dpl);

        return count($scores) > 0 ? round(array_sum($scores) / count($scores), 2) : 0.0;
    }

    public function getRataRataMitraAttribute($value = null): float
    {
        if ($value !== null) {
            return (float) $value;
        }

        $scores = array_values($this->jawaban_mitra);

        return count($scores) > 0 ? round(array_sum($scores) / count($scores), 2) : 0.0;
    }

    public function getTahunAjaranAttribute($value = null): ?string
    {
        if (! empty($value)) {
            return $value;
        }

        return $this->periodeAkademik?->nama_lengkap ?? $this->pendaftaranMbkm?->tahun_ajaran;
    }

    public function getNamaMitraSnapshotAttribute($value = null): ?string
    {
        if (! empty($value)) {
            return $value;
        }

        return $this->mitra?->nama
            ?? $this->pendaftaranMbkm?->mitra?->nama
            ?? $this->pendaftaranMbkm?->mitra_magang_text;
    }

    public function periodeAkademik(): BelongsTo
    {
        return $this->belongsTo(PeriodeAkademik::class, 'tahun_ajaran_id');
    }

    public function pendaftaranMbkm(): BelongsTo
    {
        return $this->belongsTo(PendaftaranMbkm::class);
    }

    public function mahasiswa(): BelongsTo
    {
        return $this->belongsTo(User::class, 'mahasiswa_user_id');
    }

    public function dpl(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dpl_user_id');
    }

    public function mitra(): BelongsTo
    {
        return $this->belongsTo(Mitra::class);
    }
}
