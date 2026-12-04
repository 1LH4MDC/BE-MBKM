<?php

namespace App\Models;

use App\Traits\FilterableByPeriode;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MonevMg0Evaluation extends Model
{
    use FilterableByPeriode;
    use HasUuids;

    protected $table = 'monev_mg0_evaluations';

    protected $keyType = 'string';

    public $incrementing = false;

    public const INDICATOR_CODES = [
        'A1', 'A2', 'A3',
        'B1', 'B2', 'B3', 'B4', 'B5',
        'C1',
        'D1', 'D2', 'D3', 'D4',
        'E1', 'E2', 'E3', 'E4', 'E5',
    ];

    public const ASPECT_INDICATORS = [
        'A' => ['A1', 'A2', 'A3'],
        'B' => ['B1', 'B2', 'B3', 'B4', 'B5'],
        'C' => ['C1'],
        'D' => ['D1', 'D2', 'D3', 'D4'],
        'E' => ['E1', 'E2', 'E3', 'E4', 'E5'],
    ];

    public const KATEGORI_BELUM_LENGKAP = 'Belum Lengkap';

    /**
     * Rentang desimal kontinu (pembulatan terdekat ke skala 1-5):
     * - >= 4.50 : Sangat Baik
     * - >= 3.50 : Baik
     * - >= 2.50 : Cukup
     * - >= 1.50 : Kurang
     * - <  1.50 : Sangat Kurang
     */
    public const CATEGORY_THRESHOLDS = [
        ['min' => 4.50, 'label' => 'Sangat Baik'],
        ['min' => 3.50, 'label' => 'Baik'],
        ['min' => 2.50, 'label' => 'Cukup'],
        ['min' => 1.50, 'label' => 'Kurang'],
    ];

    protected $fillable = [
        'mitra_id',
        'mahasiswa_id',
        'pendaftaran_mbkm_id',
        'monev_mitra_id',
        'pemonev_id',
        'periode_akademik_id',
        'scores',
        'aspek_scores',
        'nilai_akhir',
        'kategori',
        'is_complete',
        'temuan_kendala',
        'rekomendasi_tindak_lanjut',
    ];

    protected function casts(): array
    {
        return [
            'scores' => 'array',
            'aspek_scores' => 'array',
            'nilai_akhir' => 'decimal:2',
            'is_complete' => 'boolean',
        ];
    }

    /**
     * Menormalkan array scores agar hanya memuat key A1..E5 dengan nilai integer 1..5.
     *
     * @param  array<string, mixed>  $rawScores
     * @return array<string, int>
     */
    public static function sanitizeScores(array $rawScores): array
    {
        $sanitized = [];

        foreach (self::INDICATOR_CODES as $code) {
            if (! array_key_exists($code, $rawScores)) {
                continue;
            }

            $raw = $rawScores[$code];
            if ($raw === null || $raw === '') {
                continue;
            }

            if (is_int($raw) || (is_string($raw) && ctype_digit($raw)) || (is_float($raw) && floor($raw) === $raw)) {
                $val = (int) $raw;
                if ($val >= 1 && $val <= 5) {
                    $sanitized[$code] = $val;
                }
            }
        }

        return $sanitized;
    }

    /**
     * Menentukan kategori dari nilai akhir desimal (1.00 - 5.00).
     */
    public static function resolveKategori(float $nilaiAkhir): string
    {
        foreach (self::CATEGORY_THRESHOLDS as $threshold) {
            if ($nilaiAkhir >= $threshold['min']) {
                return $threshold['label'];
            }
        }

        return 'Sangat Kurang';
    }

    /**
     * Menghitung aspek_scores, nilai_akhir, kategori, is_complete, dan filled_count.
     *
     * @param  array<string, mixed>  $rawScores
     * @return array{
     *     scores: array<string, int>,
     *     aspek_scores: array<string, float|null>,
     *     nilai_akhir: float|null,
     *     kategori: string,
     *     is_complete: bool,
     *     filled_count: int
     * }
     */
    public static function calculateMetrics(array $rawScores): array
    {
        $scores = self::sanitizeScores($rawScores);
        $aspekScores = [];

        foreach (self::ASPECT_INDICATORS as $aspectCode => $indicatorCodes) {
            $values = [];
            foreach ($indicatorCodes as $code) {
                if (isset($scores[$code])) {
                    $values[] = $scores[$code];
                }
            }

            $aspekScores[$aspectCode] = count($values) > 0
                ? round(array_sum($values) / count($values), 2)
                : null;
        }

        $filledCount = count($scores);
        $isComplete = $filledCount === count(self::INDICATOR_CODES);

        if ($isComplete) {
            $nilaiAkhir = round(array_sum($scores) / count(self::INDICATOR_CODES), 2);
            $kategori = self::resolveKategori($nilaiAkhir);
        } else {
            $nilaiAkhir = null;
            $kategori = self::KATEGORI_BELUM_LENGKAP;
        }

        return [
            'scores' => $scores,
            'aspek_scores' => $aspekScores,
            'nilai_akhir' => $nilaiAkhir,
            'kategori' => $kategori,
            'is_complete' => $isComplete,
            'filled_count' => $filledCount,
        ];
    }

    public function mitra(): BelongsTo
    {
        return $this->belongsTo(Mitra::class);
    }

    public function mahasiswa(): BelongsTo
    {
        return $this->belongsTo(Mahasiswa::class);
    }

    public function pendaftaranMbkm(): BelongsTo
    {
        return $this->belongsTo(PendaftaranMbkm::class);
    }

    public function monevMitra(): BelongsTo
    {
        return $this->belongsTo(MonevMitra::class);
    }

    public function pemonev(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pemonev_id');
    }

    public function periodeAkademik(): BelongsTo
    {
        return $this->belongsTo(PeriodeAkademik::class);
    }
}
