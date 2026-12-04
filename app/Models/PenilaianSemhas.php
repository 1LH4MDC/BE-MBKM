<?php

namespace App\Models;

use App\Traits\FilterableByPeriode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PenilaianSemhas extends Model
{
    use FilterableByPeriode;

    protected $table = 'penilaian_semhas';

    protected $fillable = [
        'pendaftaran_mbkm_id',
        'pengajuan_semhas_id',
        'periode_akademik_id',
        'penguji_id',
        'nilai_kelengkapan_laporan',
        'deskripsi_kelengkapan_laporan',
        'nilai_slide',
        'deskripsi_slide',
        'nilai_cara_presentasi',
        'deskripsi_cara_presentasi',
        'nilai_tanya_jawab',
        'deskripsi_tanya_jawab',
    ];

    protected $appends = ['nilai_presentasi', 'rata_rata_nilai_total'];

    protected $casts = [
        'nilai_kelengkapan_laporan' => 'float',
        'nilai_slide' => 'float',
        'nilai_cara_presentasi' => 'float',
        'nilai_tanya_jawab' => 'float',
    ];

    public function getNilaiPresentasiAttribute(): float
    {
        return self::kalkulasiNilaiPresentasi(
            (float) ($this->nilai_kelengkapan_laporan ?? 0),
            (float) ($this->nilai_slide ?? 0),
            (float) ($this->nilai_cara_presentasi ?? 0),
            (float) ($this->nilai_tanya_jawab ?? 0)
        );
    }

    public function getRataRataNilaiTotalAttribute(): ?float
    {
        $items = $this->mataKuliahs;
        if ($items->isEmpty()) {
            return null;
        }
        $nilaiPresentasi = $this->nilai_presentasi;
        $totals = $items->map(fn ($mk) => PenilaianSemhasMataKuliah::kalkulasiNilaiTotal((float) ($mk->nilai_mata_kuliah ?? 0), $nilaiPresentasi));

        return round((float) $totals->avg(), 2);
    }

    public function pendaftaranMbkm(): BelongsTo
    {
        return $this->belongsTo(PendaftaranMbkm::class, 'pendaftaran_mbkm_id');
    }

    public function pengajuanSemhas(): BelongsTo
    {
        return $this->belongsTo(PengajuanSemhas::class, 'pengajuan_semhas_id');
    }

    public function periodeAkademik(): BelongsTo
    {
        return $this->belongsTo(PeriodeAkademik::class, 'periode_akademik_id');
    }

    public function penguji(): BelongsTo
    {
        return $this->belongsTo(User::class, 'penguji_id');
    }

    public function mataKuliahs(): HasMany
    {
        return $this->hasMany(PenilaianSemhasMataKuliah::class, 'penilaian_semhas_id')->chaperone();
    }

    public static function kalkulasiNilaiPresentasi(float $laporan, float $slide, float $presentasi, float $tanyaJawab): float
    {
        return round(($laporan * 0.20) + ($slide * 0.20) + ($presentasi * 0.20) + ($tanyaJawab * 0.40), 2);
    }
}
