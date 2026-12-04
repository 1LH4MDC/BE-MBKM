<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RkmMataKuliah extends Model
{
    protected $with = [
        'mataKuliah',
    ];

    protected $fillable = [
        'rkm_id',
        'mata_kuliah_id',
        'durasi_jam',
        'kompetensi',
        'status_mk',
    ];

    protected $appends = [
        'kode_mk',
        'nama_mk',
        'sks',
    ];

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

    public function rkm(): BelongsTo
    {
        return $this->belongsTo(Rkm::class);
    }

    public function mataKuliah(): BelongsTo
    {
        return $this->belongsTo(MataKuliah::class);
    }

    public function jobdesks(): HasMany
    {
        return $this->hasMany(RkmJobdesk::class)->orderBy('urutan');
    }
}
