<?php

namespace Tests\Unit;

use App\Models\MonevMg0Evaluation;
use PHPUnit\Framework\TestCase;

class MonevMg0ScoreCalculationTest extends TestCase
{
    public function test_incomplete_scores_are_marked_belum_lengkap(): void
    {
        $metrics = MonevMg0Evaluation::calculateMetrics([
            'A1' => 5,
            'A2' => 4,
            'A3' => 4,
            'C1' => 5,
        ]);

        $this->assertFalse($metrics['is_complete']);
        $this->assertSame(4, $metrics['filled_count']);
        $this->assertNull($metrics['nilai_akhir']);
        $this->assertSame('Belum Lengkap', $metrics['kategori']);
        $this->assertSame(4.33, $metrics['aspek_scores']['A']);
        $this->assertNull($metrics['aspek_scores']['B']);
        $this->assertSame(5.0, $metrics['aspek_scores']['C']);
        $this->assertNull($metrics['aspek_scores']['D']);
        $this->assertNull($metrics['aspek_scores']['E']);
    }

    public function test_complete_18_indicators_calculates_aspects_final_score_and_categories(): void
    {
        $scores = [
            'A1' => 5, 'A2' => 4, 'A3' => 4, // avg 4.33
            'B1' => 4, 'B2' => 4, 'B3' => 4, 'B4' => 4, 'B5' => 4, // avg 4.00
            'C1' => 5, // avg 5.00
            'D1' => 4, 'D2' => 4, 'D3' => 4, 'D4' => 5, // avg 4.25
            'E1' => 5, 'E2' => 5, 'E3' => 5, 'E4' => 4, 'E5' => 5, // avg 4.80
        ];

        // Total = 13 + 20 + 5 + 17 + 24 = 79 => 79 / 18 = 4.3888... => 4.39 => Baik
        $metrics = MonevMg0Evaluation::calculateMetrics($scores);

        $this->assertTrue($metrics['is_complete']);
        $this->assertSame(18, $metrics['filled_count']);
        $this->assertSame(4.33, $metrics['aspek_scores']['A']);
        $this->assertSame(4.0, $metrics['aspek_scores']['B']);
        $this->assertSame(5.0, $metrics['aspek_scores']['C']);
        $this->assertSame(4.25, $metrics['aspek_scores']['D']);
        $this->assertSame(4.8, $metrics['aspek_scores']['E']);
        $this->assertSame(4.39, $metrics['nilai_akhir']);
        $this->assertSame('Baik', $metrics['kategori']);
    }

    public function test_all_five_category_ranges(): void
    {
        $this->assertSame('Sangat Baik', MonevMg0Evaluation::resolveKategori(5.00));
        $this->assertSame('Sangat Baik', MonevMg0Evaluation::resolveKategori(4.50));
        $this->assertSame('Baik', MonevMg0Evaluation::resolveKategori(4.49));
        $this->assertSame('Baik', MonevMg0Evaluation::resolveKategori(4.00));
        $this->assertSame('Baik', MonevMg0Evaluation::resolveKategori(3.50));
        $this->assertSame('Cukup', MonevMg0Evaluation::resolveKategori(3.49));
        $this->assertSame('Cukup', MonevMg0Evaluation::resolveKategori(3.00));
        $this->assertSame('Cukup', MonevMg0Evaluation::resolveKategori(2.50));
        $this->assertSame('Kurang', MonevMg0Evaluation::resolveKategori(2.49));
        $this->assertSame('Kurang', MonevMg0Evaluation::resolveKategori(2.00));
        $this->assertSame('Kurang', MonevMg0Evaluation::resolveKategori(1.50));
        $this->assertSame('Sangat Kurang', MonevMg0Evaluation::resolveKategori(1.49));
        $this->assertSame('Sangat Kurang', MonevMg0Evaluation::resolveKategori(1.00));
    }

    public function test_sanitize_scores_ignores_unknown_and_out_of_range_values(): void
    {
        $sanitized = MonevMg0Evaluation::sanitizeScores([
            'A1' => 5,
            'A2' => '3',
            'A3' => null,
            'B1' => 0,
            'B2' => 6,
            'Z9' => 5,
        ]);

        $this->assertSame(['A1' => 5, 'A2' => 3], $sanitized);
    }
}
