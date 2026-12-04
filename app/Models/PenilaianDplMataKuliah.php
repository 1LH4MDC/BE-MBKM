<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PenilaianDplMataKuliah extends Model
{
    protected $table = 'penilaian_dpl_mata_kuliahs';

    protected $with = ['mataKuliah'];

    protected $fillable = [
        'penilaian_dpl_id',
        'mata_kuliah_id',
        'job_description',
        'nilai',
    ];

    protected $appends = ['kode_mk', 'nama_mk', 'sks'];

    protected $casts = [
        'nilai' => 'float',
    ];

    public function getKodeMkAttribute(): ?string
    {
        return $this->mataKuliah?->kode;
    }

    public function getNamaMkAttribute(): ?string
    {
        return $this->mataKuliah?->nama_mk;
    }

    public function getSksAttribute(): int
    {
        return (int) ($this->mataKuliah?->sks ?? 0);
    }

    public function penilaianDpl(): BelongsTo
    {
        return $this->belongsTo(PenilaianDpl::class, 'penilaian_dpl_id');
    }

    public function mataKuliah(): BelongsTo
    {
        return $this->belongsTo(MataKuliah::class, 'mata_kuliah_id');
    }
}
