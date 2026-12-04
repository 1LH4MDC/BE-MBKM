<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PenilaianSemhasMataKuliah extends Model
{
    protected $table = 'penilaian_semhas_mata_kuliahs';

    protected $with = ['mataKuliah'];

    protected $fillable = [
        'penilaian_semhas_id',
        'mata_kuliah_id',
        'aktivitas_pembelajaran',
        'nilai_mata_kuliah',
    ];

    protected $appends = ['kode_mk', 'nama_mk', 'sks', 'kompetensi', 'nilai_presentasi', 'nilai_total'];

    protected $casts = [
        'nilai_mata_kuliah' => 'float',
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

    public function getKompetensiAttribute(): ?string
    {
        return $this->mataKuliah?->kompetensi;
    }

    public function getNilaiPresentasiAttribute(): float
    {
        return (float) ($this->penilaianSemhas?->nilai_presentasi ?? 0);
    }

    public function getNilaiTotalAttribute(): float
    {
        return self::kalkulasiNilaiTotal((float) ($this->nilai_mata_kuliah ?? 0), $this->nilai_presentasi);
    }

    public function penilaianSemhas(): BelongsTo
    {
        return $this->belongsTo(PenilaianSemhas::class, 'penilaian_semhas_id');
    }

    public function mataKuliah(): BelongsTo
    {
        return $this->belongsTo(MataKuliah::class, 'mata_kuliah_id');
    }

    public static function kalkulasiNilaiTotal(float $nilaiMk, float $nilaiPresentasi): float
    {
        return round(($nilaiMk * 0.75) + ($nilaiPresentasi * 0.25), 2);
    }
}
