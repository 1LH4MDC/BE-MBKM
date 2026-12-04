<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CapstoneUjianTulis extends Model
{
    protected $table = 'capstone_ujian_tulis';

    protected $fillable = [
        'pendaftaran_mbkm_id',
        'nilai',
        'tanggal_ujian',
        'catatan',
        'role_penempatan',
        'diinput_oleh',
        'ditempatkan_oleh',
        'ditempatkan_at',
    ];

    protected $appends = ['mitra_penempatan_id'];

    protected $casts = [
        'nilai' => 'float',
        'tanggal_ujian' => 'date',
        'ditempatkan_at' => 'datetime',
    ];

    public function pendaftaranMbkm(): BelongsTo
    {
        return $this->belongsTo(PendaftaranMbkm::class, 'pendaftaran_mbkm_id');
    }

    public function diinputOleh(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diinput_oleh');
    }

    public function ditempatkanOleh(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ditempatkan_oleh');
    }

    public function getMitraPenempatanIdAttribute(): ?int
    {
        return $this->pendaftaranMbkm?->mitra_id ? (int) $this->pendaftaranMbkm->mitra_id : null;
    }

    public function getRolePenempatanAttribute($value = null): ?string
    {
        if (! empty($value)) {
            return $value;
        }

        if ($this->ditempatkan_at !== null && $this->relationLoaded('pendaftaranMbkm')) {
            return $this->pendaftaranMbkm?->getRawOriginal('posisi_magang') ?: null;
        }

        return null;
    }
}
