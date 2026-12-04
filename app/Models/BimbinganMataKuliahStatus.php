<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BimbinganMataKuliahStatus extends Model
{
    protected $table = 'bimbingan_mata_kuliah_statuses';

    protected $with = [
        'mataKuliah',
    ];

    protected $fillable = [
        'bimbingan_magang_id',
        'mata_kuliah_id',
        'status',
    ];

    protected $appends = [
        'kode_mk',
        'nama_mk',
        'sks',
    ];

    public function bimbinganMagang(): BelongsTo
    {
        return $this->belongsTo(BimbinganMagang::class, 'bimbingan_magang_id');
    }

    public function mataKuliah(): BelongsTo
    {
        return $this->belongsTo(MataKuliah::class, 'mata_kuliah_id');
    }

    public function getKodeMkAttribute($value = null): ?string
    {
        if (! empty($value)) {
            return $value;
        }

        return $this->mataKuliah?->kode;
    }

    public function getNamaMkAttribute($value = null): ?string
    {
        if (! empty($value)) {
            return $value;
        }

        return $this->mataKuliah?->nama_mk;
    }

    public function getSksAttribute($value = null): int
    {
        if ($value !== null) {
            return (int) $value;
        }

        return (int) ($this->mataKuliah?->sks ?? 0);
    }
}
