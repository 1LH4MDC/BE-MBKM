<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PenilaianSupervisorMataKuliah extends Model
{
    protected $table = 'penilaian_supervisor_mata_kuliahs';

    protected $with = ['mataKuliah'];

    protected $fillable = [
        'penilaian_supervisor_id',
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

    public function penilaianSupervisor(): BelongsTo
    {
        return $this->belongsTo(PenilaianSupervisor::class, 'penilaian_supervisor_id');
    }

    public function mataKuliah(): BelongsTo
    {
        return $this->belongsTo(MataKuliah::class, 'mata_kuliah_id');
    }
}
