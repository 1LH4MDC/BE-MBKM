<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SuratPengantarMahasiswa extends Model
{
    protected $fillable = [
        'surat_pengantar_id',
        'pendaftaran_mbkm_id',
        'user_id',
        'posisi_magang',
    ];

    protected $appends = [
        'nim',
        'nama_lengkap',
        'program_studi',
    ];

    public function getNimAttribute($value = null): ?string
    {
        if (! empty($value)) {
            return $value;
        }

        return $this->pendaftaranMbkm?->nim
            ?? $this->user?->mahasiswa?->nim
            ?? $this->user?->nim_nip;
    }

    public function getNamaLengkapAttribute($value = null): ?string
    {
        if (! empty($value)) {
            return $value;
        }

        return $this->pendaftaranMbkm?->nama_lengkap
            ?? $this->user?->nama;
    }

    public function getProgramStudiAttribute($value = null): ?string
    {
        if (! empty($value)) {
            return $value;
        }

        return $this->pendaftaranMbkm?->programStudi?->nama
            ?? $this->user?->mahasiswa?->programStudi?->nama;
    }

    public function suratPengantar(): BelongsTo
    {
        return $this->belongsTo(SuratPengantar::class);
    }

    public function pendaftaranMbkm(): BelongsTo
    {
        return $this->belongsTo(PendaftaranMbkm::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
