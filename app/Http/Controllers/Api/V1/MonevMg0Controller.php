<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreMonevMg0Request;
use App\Models\Mahasiswa;
use App\Models\Mitra;
use App\Models\MonevMg0Evaluation;
use App\Models\MonevMitra;
use App\Models\PendaftaranMbkm;
use App\Models\PeriodeAkademik;
use App\Models\PlottingPemonevMitra;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MonevMg0Controller extends Controller
{
    private const ALLOWED_ROLES = ['DPL', 'Tim MBKM', 'Ketua Tim MBKM', 'Admin'];

    private function hasAllowedRole(?User $user): bool
    {
        return $user !== null && $user->hasRole(self::ALLOWED_ROLES);
    }

    private function isActingAsKetuaOrAdmin(Request $request): bool
    {
        $user = $request->user();
        if (! $user || ! $user->hasRole('Ketua Tim MBKM', 'Admin')) {
            return false;
        }

        $requestedRole = $request->input('active_role')
            ?? $request->query('role')
            ?? $request->header('X-Active-Role');

        if (is_string($requestedRole) && in_array(strtolower(trim($requestedRole)), ['dpl', 'tim mbkm'], true)) {
            return false;
        }

        return true;
    }

    private function resolvePeriode(Request $request): ?PeriodeAkademik
    {
        if ($request->filled('periode_akademik_id')) {
            return PeriodeAkademik::find($request->input('periode_akademik_id'));
        }
        if ($request->filled('periode_id')) {
            return PeriodeAkademik::find($request->input('periode_id'));
        }
        if ($request->filled('tahun_ajaran')) {
            $ta = trim((string) $request->input('tahun_ajaran'));
            if ($ta !== '' && ! in_array($ta, ['Semua', 'Semua Tahun Ajaran', 'all'], true)) {
                $parts = preg_split('/\s+/', $ta);
                $th = $parts[0] ?? null;
                $sem = $parts[1] ?? null;
                $found = PeriodeAkademik::where(function ($q) use ($th, $sem, $ta) {
                    if ($th && $sem) {
                        $q->where('tahun_ajaran', $th)->where('semester', $sem);
                    } else {
                        $q->where('tahun_ajaran', $ta);
                    }
                })->first();

                if ($found) {
                    return $found;
                }
            }
        }

        return PeriodeAkademik::where('is_aktif', true)->first()
            ?? PeriodeAkademik::latest('id')->first();
    }

    /**
     * Memformat array scores agar selalu memuat tepat 18 key (A1..E5) dengan nilai int|null.
     *
     * @param  array<string, mixed>|null  $rawScores
     * @return array<string, int|null>
     */
    private function formatFullScores(?array $rawScores): array
    {
        $sanitized = MonevMg0Evaluation::sanitizeScores($rawScores ?? []);
        $full = [];

        foreach (MonevMg0Evaluation::INDICATOR_CODES as $code) {
            $full[$code] = $sanitized[$code] ?? null;
        }

        return $full;
    }

    /**
     * Memformat aspek_scores agar selalu memuat key A..E dengan nilai float|null.
     *
     * @param  array<string, mixed>|null  $rawAspekScores
     * @return array<string, float|null>
     */
    private function formatAspekScores(?array $rawAspekScores): array
    {
        $formatted = [];

        foreach (array_keys(MonevMg0Evaluation::ASPECT_INDICATORS) as $aspectCode) {
            $val = $rawAspekScores[$aspectCode] ?? null;
            $formatted[$aspectCode] = is_numeric($val) ? round((float) $val, 2) : null;
        }

        return $formatted;
    }

    /**
     * Menghitung agregat rata-rata mitra per indikator, per aspek, dan nilai akhir mitra
     * HANYA dari seluruh mahasiswa yang datanya terisi lengkap (18 indikator).
     *
     * @param  Collection<int, MonevMg0Evaluation>  $evaluations
     * @return array<string, mixed>
     */
    private function buildMitraSummary(Collection $evaluations, int $totalMahasiswa): array
    {
        $completeRows = $evaluations
            ->filter(fn (MonevMg0Evaluation $ev) => (bool) $ev->is_complete)
            ->values();

        $completeCount = $completeRows->count();
        $rataRataIndikator = [];

        foreach (MonevMg0Evaluation::INDICATOR_CODES as $code) {
            if ($completeCount === 0) {
                $rataRataIndikator[$code] = null;

                continue;
            }

            $sum = 0;
            $validCount = 0;
            foreach ($completeRows as $row) {
                $rowScores = is_array($row->scores) ? $row->scores : [];
                if (isset($rowScores[$code]) && is_numeric($rowScores[$code])) {
                    $sum += (int) $rowScores[$code];
                    $validCount++;
                }
            }

            $rataRataIndikator[$code] = $validCount > 0 ? round($sum / $validCount, 2) : null;
        }

        $rataRataAspek = [];
        foreach (MonevMg0Evaluation::ASPECT_INDICATORS as $aspectCode => $codes) {
            if ($completeCount === 0) {
                $rataRataAspek[$aspectCode] = null;

                continue;
            }

            $vals = [];
            foreach ($codes as $code) {
                if ($rataRataIndikator[$code] !== null) {
                    $vals[] = $rataRataIndikator[$code];
                }
            }

            $rataRataAspek[$aspectCode] = count($vals) > 0
                ? round(array_sum($vals) / count($vals), 2)
                : null;
        }

        $nilaiAkhirMitra = null;
        $kategoriMitra = MonevMg0Evaluation::KATEGORI_BELUM_LENGKAP;

        if ($completeCount > 0) {
            $totalNilaiAkhir = $completeRows->reduce(
                fn (float $carry, MonevMg0Evaluation $ev) => $carry + (float) ($ev->nilai_akhir ?? 0),
                0.0
            );
            $nilaiAkhirMitra = round($totalNilaiAkhir / $completeCount, 2);
            $kategoriMitra = MonevMg0Evaluation::resolveKategori($nilaiAkhirMitra);
        }

        return [
            'total_mahasiswa' => $totalMahasiswa,
            'total_complete' => $completeCount,
            'total_incomplete' => max(0, $totalMahasiswa - $completeCount),
            'rata_rata_indikator' => $rataRataIndikator,
            'rata_rata_aspek' => $rataRataAspek,
            'nilai_akhir_mitra' => $nilaiAkhirMitra,
            'kategori_mitra' => $kategoriMitra,
        ];
    }

    /**
     * Memformat 1 baris mahasiswa + evaluasinya menjadi payload API yang konsisten.
     *
     * @return array<string, mixed>
     */
    private function formatStudentEvaluationRow(
        PendaftaranMbkm $pendaftaran,
        ?Mahasiswa $mahasiswa,
        ?MonevMg0Evaluation $evaluation
    ): array {
        $fullScores = $this->formatFullScores($evaluation?->scores);
        $filledCount = count(array_filter($fullScores, fn ($v) => $v !== null));
        $isComplete = (bool) ($evaluation?->is_complete ?? false);

        return [
            'evaluation_id' => $evaluation?->id,
            'mahasiswa_id' => $mahasiswa?->id,
            'pendaftaran_mbkm_id' => $pendaftaran->id,
            'nim' => $pendaftaran->nim ?? $mahasiswa?->nim ?? '-',
            'nama_lengkap' => $pendaftaran->nama_lengkap ?? $pendaftaran->user?->nama ?? '-',
            'program_studi' => $pendaftaran->programStudi?->nama ?? '-',
            'posisi_magang' => $pendaftaran->posisi_magang ?? '-',
            'dpl' => $pendaftaran->dpl?->nama ?? '-',
            'scores' => $fullScores,
            'aspek_scores' => $this->formatAspekScores($evaluation?->aspek_scores),
            'nilai_akhir' => ($isComplete && $evaluation?->nilai_akhir !== null)
                ? round((float) $evaluation->nilai_akhir, 2)
                : null,
            'kategori' => $evaluation
                ? ($evaluation->kategori ?? MonevMg0Evaluation::KATEGORI_BELUM_LENGKAP)
                : MonevMg0Evaluation::KATEGORI_BELUM_LENGKAP,
            'is_complete' => $isComplete,
            'filled_count' => $filledCount,
            'temuan_kendala' => $evaluation?->temuan_kendala ?? '',
            'rekomendasi_tindak_lanjut' => $evaluation?->rekomendasi_tindak_lanjut ?? '',
            'pemonev_id' => $evaluation?->pemonev_id,
            'pemonev_nama' => $evaluation?->pemonev?->nama,
            'updated_at' => $evaluation?->updated_at?->toISOString(),
        ];
    }

    /**
     * GET /api/v1/monev-mitra/mg-0/{mitra_id}
     * Mengambil seluruh data evaluasi MG-0 mahasiswa di mitra tersebut beserta agregat rata-rata mitra per indikator.
     */
    public function show(Request $request, int $mitra_id): JsonResponse
    {
        $user = $request->user();
        if (! $this->hasAllowedRole($user)) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_FORBIDDEN_ROLE',
                'message' => 'Anda tidak memiliki hak akses untuk mengakses instrumen Monev Onboarding (MG-0).',
            ], 403);
        }

        $periode = $this->resolvePeriode($request);
        if (! $periode) {
            return response()->json([
                'success' => false,
                'message' => 'Periode akademik tidak ditemukan.',
            ], 404);
        }

        $mitra = Mitra::findOrFail($mitra_id);

        $isAssigned = PlottingPemonevMitra::where('mitra_id', $mitra->id)
            ->where('periode_akademik_id', $periode->id)
            ->where('dosen_id', $user->id)
            ->exists();

        $isPrivileged = $this->isActingAsKetuaOrAdmin($request);

        if (! $isAssigned && ! $isPrivileged) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_MONEV_FORBIDDEN_SCOPE',
                'message' => 'Anda tidak memiliki hak akses untuk melihat data Monev MG-0 mitra ini.',
            ], 403);
        }

        $canEdit = $isAssigned && (bool) $periode->is_aktif;

        $pendaftarList = PendaftaranMbkm::with(['user.mahasiswa', 'programStudi', 'dpl.dosen'])
            ->where('mitra_id', $mitra->id)
            ->where('periode_akademik_id', $periode->id)
            ->whereIn('status', ['Terverifikasi', 'Disetujui'])
            ->orderBy('id')
            ->get();

        $mahasiswaIds = $pendaftarList
            ->map(fn (PendaftaranMbkm $p) => $p->user?->mahasiswa?->id)
            ->filter()
            ->values();

        $savedEvaluations = MonevMg0Evaluation::with('pemonev')
            ->where('mitra_id', $mitra->id)
            ->where('periode_akademik_id', $periode->id)
            ->when($mahasiswaIds->isNotEmpty(), fn ($q) => $q->whereIn('mahasiswa_id', $mahasiswaIds))
            ->get();

        $evalsByMahasiswaId = $savedEvaluations->keyBy('mahasiswa_id');

        $rows = $pendaftarList
            ->filter(fn (PendaftaranMbkm $p) => $p->user?->mahasiswa !== null)
            ->map(function (PendaftaranMbkm $p) use ($evalsByMahasiswaId) {
                $mahasiswa = $p->user->mahasiswa;
                $eval = $evalsByMahasiswaId->get($mahasiswa->id);

                return $this->formatStudentEvaluationRow($p, $mahasiswa, $eval);
            })
            ->values();

        $mitraSummary = $this->buildMitraSummary($savedEvaluations, $rows->count());

        return response()->json([
            'success' => true,
            'data' => [
                'mitra' => [
                    'id' => $mitra->id,
                    'nama' => $mitra->nama,
                    'alamat' => $mitra->alamat ?? '-',
                ],
                'periode_akademik' => [
                    'id' => $periode->id,
                    'nama_lengkap' => $periode->nama_lengkap,
                    'is_aktif' => (bool) $periode->is_aktif,
                ],
                'is_assigned' => $isAssigned,
                'can_edit' => $canEdit,
                'evaluations' => $rows,
                'mitra_summary' => $mitraSummary,
            ],
        ]);
    }

    /**
     * POST /api/v1/monev-mitra/mg-0/submit
     * Menyimpan atau meng-update evaluasi indikator MG-0 per mahasiswa.
     */
    public function submit(StoreMonevMg0Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->hasAllowedRole($user)) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_FORBIDDEN_ROLE',
                'message' => 'Anda tidak memiliki hak akses untuk menyimpan evaluasi Monev Onboarding (MG-0).',
            ], 403);
        }

        $periode = $this->resolvePeriode($request);
        if (! $periode) {
            return response()->json([
                'success' => false,
                'message' => 'Tahun ajaran aktif tidak ditemukan.',
            ], 422);
        }

        $validated = $request->validated();
        $mitraId = (int) $validated['mitra_id'];
        $mahasiswaId = (int) $validated['mahasiswa_id'];

        $isAssigned = PlottingPemonevMitra::where('mitra_id', $mitraId)
            ->where('periode_akademik_id', $periode->id)
            ->where('dosen_id', $user->id)
            ->exists();

        if (! $isAssigned) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_NOT_ASSIGNED_PEMONEV',
                'message' => 'Anda tidak memiliki hak pengisian karena bukan dosen pemonev yang ditugaskan pada mitra ini.',
            ], 403);
        }

        $mahasiswa = Mahasiswa::with('user')->findOrFail($mahasiswaId);

        $pendaftaranQuery = PendaftaranMbkm::with(['user.mahasiswa', 'programStudi', 'dpl.dosen'])
            ->where('mitra_id', $mitraId)
            ->where('periode_akademik_id', $periode->id)
            ->where('user_id', $mahasiswa->user_id)
            ->whereIn('status', ['Terverifikasi', 'Disetujui']);

        if (! empty($validated['pendaftaran_mbkm_id'])) {
            $pendaftaranQuery->where('id', (int) $validated['pendaftaran_mbkm_id']);
        }

        $pendaftaran = $pendaftaranQuery->first();

        if (! $pendaftaran) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_MAHASISWA_NOT_IN_MITRA',
                'message' => 'Mahasiswa tidak terdaftar sebagai peserta magang terverifikasi pada mitra dan periode akademik ini.',
            ], 422);
        }

        $metrics = MonevMg0Evaluation::calculateMetrics($validated['scores'] ?? []);

        $monevMitra = MonevMitra::where('mitra_id', $mitraId)
            ->where('periode_akademik_id', $periode->id)
            ->where('periode_monev', 'Minggu ke-0')
            ->first();

        $temuanKendala = isset($validated['temuan_kendala']) && trim((string) $validated['temuan_kendala']) !== ''
            ? trim((string) $validated['temuan_kendala'])
            : null;
        $rekomendasi = isset($validated['rekomendasi_tindak_lanjut']) && trim((string) $validated['rekomendasi_tindak_lanjut']) !== ''
            ? trim((string) $validated['rekomendasi_tindak_lanjut'])
            : null;

        /** @var MonevMg0Evaluation $evaluation */
        $evaluation = DB::transaction(function () use (
            $mitraId,
            $mahasiswa,
            $periode,
            $pendaftaran,
            $monevMitra,
            $user,
            $metrics,
            $temuanKendala,
            $rekomendasi
        ) {
            return MonevMg0Evaluation::updateOrCreate(
                [
                    'mitra_id' => $mitraId,
                    'mahasiswa_id' => $mahasiswa->id,
                    'periode_akademik_id' => $periode->id,
                ],
                [
                    'pendaftaran_mbkm_id' => $pendaftaran->id,
                    'monev_mitra_id' => $monevMitra?->id,
                    'pemonev_id' => $user->id,
                    'scores' => $metrics['scores'],
                    'aspek_scores' => $metrics['aspek_scores'],
                    'nilai_akhir' => $metrics['nilai_akhir'],
                    'kategori' => $metrics['kategori'],
                    'is_complete' => $metrics['is_complete'],
                    'temuan_kendala' => $temuanKendala,
                    'rekomendasi_tindak_lanjut' => $rekomendasi,
                ]
            );
        });

        $evaluation->load('pemonev');

        $activeMahasiswaIds = PendaftaranMbkm::with('user.mahasiswa')
            ->where('mitra_id', $mitraId)
            ->where('periode_akademik_id', $periode->id)
            ->whereIn('status', ['Terverifikasi', 'Disetujui'])
            ->get()
            ->map(fn (PendaftaranMbkm $p) => $p->user?->mahasiswa?->id)
            ->filter()
            ->values();

        $allEvaluations = MonevMg0Evaluation::where('mitra_id', $mitraId)
            ->where('periode_akademik_id', $periode->id)
            ->when($activeMahasiswaIds->isNotEmpty(), fn ($q) => $q->whereIn('mahasiswa_id', $activeMahasiswaIds))
            ->get();

        $mitraSummary = $this->buildMitraSummary($allEvaluations, $activeMahasiswaIds->count());

        $namaMahasiswa = $pendaftaran->nama_lengkap ?? $mahasiswa->user?->nama ?? 'Mahasiswa';
        $message = $metrics['is_complete']
            ? "Evaluasi Monev MG-0 untuk {$namaMahasiswa} berhasil disimpan (Nilai Akhir: ".number_format((float) $metrics['nilai_akhir'], 2)." - {$metrics['kategori']})."
            : "Evaluasi Monev MG-0 untuk {$namaMahasiswa} tersimpan ({$metrics['filled_count']}/18 indikator terisi — status: Belum Lengkap).";

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => [
                'evaluation' => $this->formatStudentEvaluationRow($pendaftaran, $mahasiswa, $evaluation),
                'mitra_summary' => $mitraSummary,
            ],
        ]);
    }
}
