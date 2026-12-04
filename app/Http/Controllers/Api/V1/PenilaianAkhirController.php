<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BimbinganMagang;
use App\Models\PendaftaranMbkm;
use App\Models\PenilaianDpl;
use App\Models\PenilaianDplMataKuliah;
use App\Models\PenilaianSupervisor;
use App\Models\PenilaianSupervisorMataKuliah;
use App\Models\PeriodeAkademik;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class PenilaianAkhirController extends Controller
{
    private function resolvePeriode(Request $request): ?PeriodeAkademik
    {
        if ($request->filled('periode_akademik_id')) {
            return PeriodeAkademik::find($request->input('periode_akademik_id'));
        }
        if ($request->filled('periode_id')) {
            return PeriodeAkademik::find($request->input('periode_id'));
        }
        if ($request->filled('tahun_ajaran')) {
            $rawTa = trim((string) $request->input('tahun_ajaran'));
            if (! in_array(strtolower($rawTa), ['semua', 'semua tahun ajaran', 'all'], true)) {
                $parts = preg_split('/\s+/', $rawTa);
                $th = $parts[0] ?? null;
                $sem = $parts[1] ?? null;
                $found = PeriodeAkademik::where(function ($q) use ($th, $sem, $rawTa) {
                    if ($th && $sem) {
                        $q->where('tahun_ajaran', $th)->where('semester', $sem);
                    } else {
                        $q->where('tahun_ajaran', $rawTa);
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

    private function getActiveMataKuliahs(PendaftaranMbkm $pendaftaran, bool $includeJobdesks = true): array
    {
        $rkmItems = $pendaftaran->rkm?->items ?? collect();

        return $rkmItems->filter(function ($item) {
            return is_null($item->status_mk)
                || ! in_array(strtolower((string) $item->status_mk), ['drop', 'dropped'], true);
        })->map(function ($item) use ($includeJobdesks) {
            $jobdeskList = [];
            $jobDescription = $item->job_description ?? '-';
            if ($includeJobdesks) {
                $jobdeskList = $item->jobdesks ? $item->jobdesks->pluck('deskripsi')->filter()->values()->all() : [];
                $jobDescription = ! empty($jobdeskList)
                    ? implode("\n", array_map(fn ($d, $i) => ($i + 1).". {$d}", $jobdeskList, array_keys($jobdeskList)))
                    : ($item->job_description ?? '-');
            }

            return [
                'mata_kuliah_id' => $item->mata_kuliah_id,
                'kode_mk' => $item->kode_mk,
                'nama_mk' => $item->nama_mk,
                'sks' => (int) $item->sks,
                'jobdesks' => $jobdeskList,
                'job_description' => $jobDescription,
            ];
        })->values()->all();
    }

    private function hitungRekapMahasiswa(PendaftaranMbkm $pendaftaran, bool $includeJobdesks = true): array
    {
        $activeMks = $this->getActiveMataKuliahs($pendaftaran, $includeJobdesks);

        if ($pendaftaran->isCapstone()) {
            $dpl = $pendaftaran->penilaianDpl;
            $sudahDpl = $dpl !== null;
            $dplMks = $dpl?->mataKuliahs ?? collect();

            $bimbinganCount = isset($pendaftaran->bimbingans_count)
                ? (int) $pendaftaran->bimbingans_count
                : ($pendaftaran->relationLoaded('bimbingans')
                    ? $pendaftaran->bimbingans->count()
                    : (int) $pendaftaran->bimbingans()->count());
            $bimbinganTerpenuhi = $bimbinganCount >= 8;
            $kuisionerTerisi = (bool) $pendaftaran->sudah_isi_kuisioner;

            $mataKuliahResults = [];
            $nilaiAkhirList = [];

            foreach ($activeMks as $mk) {
                $kodeMk = $mk['kode_mk'];
                $nilaiDplRecord = $dplMks->firstWhere('mata_kuliah_id', $mk['mata_kuliah_id'])
                    ?? $dplMks->firstWhere('kode_mk', $kodeMk);

                $valDpl = $nilaiDplRecord !== null ? (float) $nilaiDplRecord->nilai : null;
                if ($valDpl !== null) {
                    $nilaiAkhirList[] = $valDpl;
                }

                $mataKuliahResults[] = [
                    'mata_kuliah_id' => $mk['mata_kuliah_id'],
                    'kode_mk' => $mk['kode_mk'],
                    'nama_mk' => $mk['nama_mk'],
                    'sks' => $mk['sks'],
                    'job_description' => $mk['job_description'],
                    'nilai_supervisor' => null,
                    'nilai_dpl' => $valDpl,
                    'nilai_penguji' => null,
                    'nilai_akhir' => $valDpl,
                ];
            }

            $allMkScored = count($activeMks) > 0 && count($nilaiAkhirList) === count($activeMks);
            $isNilaiReleased = $bimbinganTerpenuhi && $kuisionerTerisi && $sudahDpl && $allMkScored;

            $rataRataDpl = $dpl?->rata_rata_nilai !== null ? (float) $dpl->rata_rata_nilai : null;
            $rataRataAkhir = $allMkScored ? round(array_sum($nilaiAkhirList) / count($nilaiAkhirList), 2) : $rataRataDpl;

            $komponenTerisi = ($sudahDpl && $allMkScored) ? 1 : 0;
            $statusKelengkapan = $isNilaiReleased
                ? 'Lengkap'
                : (($sudahDpl || $bimbinganTerpenuhi || $kuisionerTerisi) ? 'Sebagian' : 'Belum Dinilai');

            return [
                'jenis_pendaftaran' => 'capstone',
                'komponen_terisi' => $komponenTerisi,
                'status_kelengkapan' => $statusKelengkapan,
                'sudah_nilai_supervisor' => false,
                'sudah_nilai_dpl' => $sudahDpl,
                'sudah_nilai_penguji' => false,
                'is_nilai_released' => $isNilaiReleased,
                'syarat_capstone' => [
                    'bimbingan_count' => $bimbinganCount,
                    'min_bimbingan' => 8,
                    'bimbingan_terpenuhi' => $bimbinganTerpenuhi,
                    'sudah_isi_kuisioner' => $kuisionerTerisi,
                    'nilai_dpl_terisi' => $sudahDpl && $allMkScored,
                    'is_nilai_released' => $isNilaiReleased,
                ],
                'nama_supervisor' => null,
                'rata_rata_supervisor' => null,
                'rata_rata_dpl' => $rataRataDpl,
                'rata_rata_penguji' => null,
                'rata_rata_nilai_akhir' => $rataRataAkhir,
                'mata_kuliahs' => $mataKuliahResults,
            ];
        }

        $spv = $pendaftaran->penilaianSupervisor;
        $dpl = $pendaftaran->penilaianDpl;
        $penguji = $pendaftaran->penilaianSemhas;

        $sudahSpv = $spv !== null;
        $sudahDpl = $dpl !== null;
        $sudahPenguji = $penguji !== null;

        $komponenTerisi = ($sudahSpv ? 1 : 0) + ($sudahDpl ? 1 : 0) + ($sudahPenguji ? 1 : 0);
        $statusKelengkapan = match ($komponenTerisi) {
            3 => 'Lengkap',
            1, 2 => 'Sebagian',
            default => 'Belum Dinilai',
        };

        $spvMks = $spv?->mataKuliahs ?? collect();
        $dplMks = $dpl?->mataKuliahs ?? collect();
        $pengujiMks = $penguji?->mataKuliahs ?? collect();

        $mataKuliahResults = [];
        $nilaiAkhirList = [];

        foreach ($activeMks as $mk) {
            $kodeMk = $mk['kode_mk'];

            $nilaiSpvRecord = $spvMks->firstWhere('kode_mk', $kodeMk);
            $nilaiDplRecord = $dplMks->firstWhere('kode_mk', $kodeMk);
            $nilaiPengujiRecord = $pengujiMks->firstWhere('kode_mk', $kodeMk);

            $valSpv = $nilaiSpvRecord !== null ? (float) $nilaiSpvRecord->nilai : null;
            $valDpl = $nilaiDplRecord !== null ? (float) $nilaiDplRecord->nilai : null;
            $valPenguji = $nilaiPengujiRecord !== null ? (float) $nilaiPengujiRecord->nilai_total : null;

            $nilaiAkhirMk = null;
            if ($valSpv !== null && $valDpl !== null && $valPenguji !== null) {
                $nilaiAkhirMk = round(($valSpv * 0.45) + ($valDpl * 0.35) + ($valPenguji * 0.20), 2);
                $nilaiAkhirList[] = $nilaiAkhirMk;
            }

            $mataKuliahResults[] = [
                'mata_kuliah_id' => $mk['mata_kuliah_id'],
                'kode_mk' => $mk['kode_mk'],
                'nama_mk' => $mk['nama_mk'],
                'sks' => $mk['sks'],
                'job_description' => $mk['job_description'],
                'nilai_supervisor' => $valSpv,
                'nilai_dpl' => $valDpl,
                'nilai_penguji' => $valPenguji,
                'nilai_akhir' => $nilaiAkhirMk,
            ];
        }

        $rataRataAkhir = null;
        if ($komponenTerisi === 3 && count($nilaiAkhirList) === count($activeMks) && count($activeMks) > 0) {
            $rataRataAkhir = round(array_sum($nilaiAkhirList) / count($nilaiAkhirList), 2);
        }

        return [
            'komponen_terisi' => $komponenTerisi,
            'status_kelengkapan' => $statusKelengkapan,
            'sudah_nilai_supervisor' => $sudahSpv,
            'sudah_nilai_dpl' => $sudahDpl,
            'sudah_nilai_penguji' => $sudahPenguji,
            'nama_supervisor' => $spv?->nama_supervisor,
            'rata_rata_supervisor' => $spv?->rata_rata_nilai !== null ? (float) $spv->rata_rata_nilai : null,
            'rata_rata_dpl' => $dpl?->rata_rata_nilai !== null ? (float) $dpl->rata_rata_nilai : null,
            'rata_rata_penguji' => $penguji?->rata_rata_nilai_total !== null ? (float) $penguji->rata_rata_nilai_total : null,
            'rata_rata_nilai_akhir' => $rataRataAkhir,
            'mata_kuliahs' => $mataKuliahResults,
        ];
    }

    public function showSupervisor(Request $request, int $pendaftaranId): JsonResponse
    {
        $user = $request->user();

        $pendaftaran = PendaftaranMbkm::with([
            'user',
            'programStudi',
            'mitra',
            'dpl.dosen',
            'picVerifikator',
            'periodeAkademik',
            'pengajuanSemhas',
            'penilaianSupervisor.mataKuliahs',
            'rkm.items' => function ($q) {
                $q->where(function ($sub) {
                    $sub->whereNull('status_mk')
                        ->orWhereNotIn('status_mk', ['drop', 'dropped']);
                })->with(['jobdesks' => fn ($jq) => $jq->orderBy('urutan')]);
            },
        ])->findOrFail($pendaftaranId);

        $isAssignedPic = (int) $pendaftaran->pic_verifikator_id === (int) $user->id;
        $isKetua = $user->hasRole('Ketua Tim MBKM');
        $isAdmin = $user->hasRole('Admin');

        if (! $isAssignedPic && ! $isKetua && ! $isAdmin) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki hak akses untuk melihat atau menginput nilai supervisor mahasiswa ini.',
            ], Response::HTTP_FORBIDDEN);
        }

        $semhas = $pendaftaran->pengajuanSemhas;
        $isSemhasLocked = $semhas !== null && (
            in_array($semhas->status_kelayakan, ['Layak Semhas', 'Layak (Override Ketua)'], true)
            || (bool) $semhas->is_override_ketua
        );

        $periodeAktif = PeriodeAkademik::where('is_aktif', true)->first();
        $isPeriodeAktif = $periodeAktif && (int) $pendaftaran->periode_akademik_id === (int) $periodeAktif->id;
        $canEdit = ($isAssignedPic || $isAdmin) && $isPeriodeAktif && ! $isSemhasLocked;

        $spv = $pendaftaran->penilaianSupervisor;

        $mataKuliahs = $this->getActiveMataKuliahs($pendaftaran);

        $penilaianData = null;
        if ($spv) {
            $penilaianData = [
                'id' => $spv->id,
                'nama_supervisor' => $spv->nama_supervisor,
                'rata_rata_nilai' => (float) $spv->rata_rata_nilai,
                'updated_at' => $spv->updated_at?->toISOString(),
                'mata_kuliahs' => $spv->mataKuliahs->map(fn ($mk) => [
                    'id' => $mk->id,
                    'mata_kuliah_id' => $mk->mata_kuliah_id,
                    'kode_mk' => $mk->kode_mk,
                    'nama_mk' => $mk->nama_mk,
                    'sks' => (int) $mk->sks,
                    'job_description' => $mk->job_description,
                    'nilai' => (float) $mk->nilai,
                ])->values()->all(),
            ];
        }

        $berkasNilaiSupervisor = [
            'nama' => $semhas?->nilai_supervisor_name ?: ($semhas?->nilai_supervisor_path ? basename($semhas->nilai_supervisor_path) : null),
            'stream_url' => $semhas?->id ? url("/api/v1/semhas/{$semhas->id}/file/nilai_supervisor") : null,
            'download_url' => $semhas?->id ? url("/api/v1/semhas/{$semhas->id}/file/nilai_supervisor?mode=download") : null,
        ];

        return response()->json([
            'success' => true,
            'data' => [
                'pendaftaran_mbkm_id' => $pendaftaran->id,
                'nim' => $pendaftaran->nim,
                'nama_lengkap' => $pendaftaran->nama_lengkap,
                'program_studi' => $pendaftaran->programStudi?->nama ?? 'Teknologi Informasi',
                'mitra_magang' => $pendaftaran->mitra?->nama ?? $pendaftaran->mitra_magang_text ?? '-',
                'posisi_magang' => $pendaftaran->posisi_magang ?? '-',
                'tahun_ajaran' => $pendaftaran->tahun_ajaran,
                'periode_akademik_id' => $pendaftaran->periode_akademik_id,
                'is_periode_aktif' => $isPeriodeAktif,
                'is_semhas_locked' => $isSemhasLocked,
                'can_edit' => $canEdit,
                'berkas_nilai_supervisor' => $berkasNilaiSupervisor,
                'mata_kuliah_konversi' => $mataKuliahs,
                'penilaian_supervisor' => $penilaianData,
            ],
        ]);
    }

    public function storeSupervisor(Request $request, int $pendaftaranId): JsonResponse
    {
        $user = $request->user();
        $pendaftaran = PendaftaranMbkm::with('pengajuanSemhas')->findOrFail($pendaftaranId);

        $isAdmin = $user->hasRole('Admin');
        if (! $isAdmin && (int) $pendaftaran->pic_verifikator_id !== (int) $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Anda bukan PIC verifikator untuk mahasiswa ini.',
            ], Response::HTTP_FORBIDDEN);
        }

        $semhas = $pendaftaran->pengajuanSemhas;
        $isSemhasLocked = $semhas !== null && (
            in_array($semhas->status_kelayakan, ['Layak Semhas', 'Layak (Override Ketua)'], true)
            || (bool) $semhas->is_override_ketua
        );

        if ($isSemhasLocked) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_NILAI_SPV_LOCKED',
                'message' => 'Nilai Supervisor terkunci permanen karena status mahasiswa sudah ditetapkan Layak Semhas.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $validated = $request->validate([
            'nama_supervisor' => ['required', 'string', 'max:255'],
            'nilai_mata_kuliahs' => ['required', 'array', 'min:1'],
            'nilai_mata_kuliahs.*.kode_mk' => ['required', 'string'],
            'nilai_mata_kuliahs.*.nama_mk' => ['required', 'string'],
            'nilai_mata_kuliahs.*.sks' => ['nullable', 'integer'],
            'nilai_mata_kuliahs.*.mata_kuliah_id' => ['nullable', 'integer'],
            'nilai_mata_kuliahs.*.job_description' => ['nullable', 'string'],
            'nilai_mata_kuliahs.*.nilai' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        $scores = array_map(fn ($m) => (float) $m['nilai'], $validated['nilai_mata_kuliahs']);
        $rataRata = count($scores) > 0 ? round(array_sum($scores) / count($scores), 2) : 0;

        $record = DB::transaction(function () use ($pendaftaran, $user, $validated) {
            $spv = PenilaianSupervisor::updateOrCreate(
                ['pendaftaran_mbkm_id' => $pendaftaran->id],
                [
                    'periode_akademik_id' => $pendaftaran->periode_akademik_id,
                    'pic_id' => $user->id,
                    'nama_supervisor' => trim($validated['nama_supervisor']),
                ]
            );

            foreach ($validated['nilai_mata_kuliahs'] as $mk) {
                $mkId = $mk['mata_kuliah_id'] ?? null;
                if (! $mkId && ! empty($mk['kode_mk'])) {
                    $mkId = \App\Models\MataKuliah::where('kode', $mk['kode_mk'])->value('id');
                }
                PenilaianSupervisorMataKuliah::updateOrCreate(
                    [
                        'penilaian_supervisor_id' => $spv->id,
                        'mata_kuliah_id' => $mkId,
                    ],
                    [
                        'job_description' => $mk['job_description'] ?? null,
                        'nilai' => (float) $mk['nilai'],
                    ]
                );
            }

            return $spv->load('mataKuliahs');
        });

        return response()->json([
            'success' => true,
            'message' => 'Nilai supervisor mitra berhasil disimpan.',
            'data' => [
                'id' => $record->id,
                'nama_supervisor' => $record->nama_supervisor,
                'rata_rata_nilai' => (float) $record->rata_rata_nilai,
                'mata_kuliahs' => $record->mataKuliahs->map(fn ($mk) => [
                    'kode_mk' => $mk->kode_mk,
                    'nama_mk' => $mk->nama_mk,
                    'nilai' => (float) $mk->nilai,
                ]),
            ],
        ]);
    }

    public function indexDpl(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->hasRole('DPL')) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki hak akses sebagai Dosen Pembimbing Lapangan.',
            ], Response::HTTP_FORBIDDEN);
        }

        $isAllTahunAjaran = $request->filled('tahun_ajaran')
            && in_array(strtolower(trim((string) $request->input('tahun_ajaran'))), ['semua', 'semua tahun ajaran', 'all'], true);
        $periode = $isAllTahunAjaran ? null : $this->resolvePeriode($request);

        $query = PendaftaranMbkm::with([
            'user.mahasiswa',
            'programStudi',
            'mitra',
            'periodeAkademik',
            'penilaianDpl.mataKuliahs',
        ])
            ->withCount('bimbingans')
            ->where('dpl_id', $user->id)
            ->where('status', 'Terverifikasi')
            ->whereHas('rkm', fn ($rq) => $rq->where('status', 'Disetujui'))
            ->where(function ($q) {
                $q->where('jenis_pendaftaran', '!=', 'capstone')
                    ->orWhereHas('dpl.roles', fn ($r) => $r->whereIn('name', ['Tim Capstone', 'Ketua Capstone']));
            });

        if ($periode) {
            $query->where('periode_akademik_id', $periode->id);
        }

        if ($request->filled('jenis_pendaftaran') && in_array($request->input('jenis_pendaftaran'), ['mbkm', 'capstone'], true)) {
            $query->where('jenis_pendaftaran', $request->input('jenis_pendaftaran'));
        }

        if ($request->filled('prodi') && ! in_array($request->input('prodi'), ['Semua', 'Semua Prodi'], true)) {
            $prodi = $request->input('prodi');
            $query->whereHas('programStudi', function ($q) use ($prodi) {
                $q->where('nama', $prodi)->orWhere('kode', $prodi);
            });
        }

        if ($request->filled('search')) {
            $search = trim($request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('posisi_magang', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u->where('nama', 'like', "%{$search}%")->orWhere('nim_nip', 'like', "%{$search}%"))
                    ->orWhereHas('user.mahasiswa', fn ($m) => $m->where('nim', 'like', "%{$search}%"))
                    ->orWhereHas('mitra', fn ($mq) => $mq->where('nama', 'like', "%{$search}%"));
            });
        }

        $students = $query->orderBy('id', 'desc')->get();

        $data = $students->map(function (PendaftaranMbkm $p) {
            $bimbinganCount = (int) ($p->bimbingans_count ?? 0);
            $isUnlocked = $bimbinganCount >= 8;
            $dplRecord = $p->penilaianDpl;
            $sudahDinilai = $dplRecord !== null;

            return [
                'pendaftaran_mbkm_id' => $p->id,
                'jenis_pendaftaran' => $p->jenis_pendaftaran ?? 'mbkm',
                'nim' => $p->nim,
                'nama_lengkap' => $p->nama_lengkap,
                'program_studi' => $p->programStudi?->nama ?? 'Teknologi Informasi',
                'mitra_magang' => $p->mitra?->nama ?? $p->mitra_magang_text ?? '-',
                'posisi_magang' => $p->posisi_magang ?? '-',
                'tahun_ajaran' => $p->tahun_ajaran,
                'periode_akademik_id' => $p->periode_akademik_id,
                'bimbingan_count' => $bimbinganCount,
                'min_bimbingan' => 8,
                'is_unlocked' => $isUnlocked,
                'sudah_dinilai' => $sudahDinilai,
                'rata_rata_nilai_dpl' => $dplRecord?->rata_rata_nilai !== null ? (float) $dplRecord->rata_rata_nilai : null,
            ];
        });

        if ($request->filled('status_penilaian') && ! in_array($request->input('status_penilaian'), ['Semua', 'Semua Status'], true)) {
            $status = $request->input('status_penilaian');
            $data = $data->filter(function ($item) use ($status) {
                if (in_array($status, ['Sudah Dinilai', 'Sudah'], true)) {
                    return $item['sudah_dinilai'] === true;
                }
                if (in_array($status, ['Belum Dinilai', 'Belum'], true)) {
                    return $item['sudah_dinilai'] === false && $item['is_unlocked'] === true;
                }
                if (in_array($status, ['Terkunci', 'Terkunci (< 8 Bimbingan)'], true)) {
                    return $item['is_unlocked'] === false;
                }

                return true;
            })->values();
        }

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    public function showDpl(Request $request, int $pendaftaranId): JsonResponse
    {
        $user = $request->user();

        $pendaftaran = PendaftaranMbkm::with([
            'user.mahasiswa',
            'programStudi',
            'mitra',
            'dpl.dosen',
            'periodeAkademik',
            'penilaianDpl.mataKuliahs',
            'rkm.items' => function ($q) {
                $q->where(function ($sub) {
                    $sub->whereNull('status_mk')
                        ->orWhere('status_mk', 'aktif')
                        ->orWhere('status_mk', '!=', 'drop');
                })->with(['jobdesks' => fn ($jq) => $jq->orderBy('urutan')]);
            },
        ])->withCount('bimbingans')->findOrFail($pendaftaranId);

        $isAssignedDpl = (int) $pendaftaran->dpl_id === (int) $user->id;
        $isKetua = ! $pendaftaran->isCapstone() && $user->hasRole('Ketua Tim MBKM');
        $isAdmin = $user->hasRole('Admin');

        if (! $isAssignedDpl && ! $isKetua && ! $isAdmin) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki hak akses untuk melihat atau menilai bimbingan mahasiswa ini.',
            ], Response::HTTP_FORBIDDEN);
        }

        $bimbinganCount = (int) ($pendaftaran->bimbingans_count ?? 0);
        $isUnlocked = $bimbinganCount >= 8;

        $periodeAktif = PeriodeAkademik::where('is_aktif', true)->first();
        $isPeriodeAktif = $periodeAktif && (int) $pendaftaran->periode_akademik_id === (int) $periodeAktif->id;
        $canEdit = ($isAssignedDpl || $isAdmin) && $isUnlocked && $isPeriodeAktif;

        $mataKuliahs = $this->getActiveMataKuliahs($pendaftaran);
        $dplRecord = $pendaftaran->penilaianDpl;

        $penilaianData = null;
        if ($dplRecord) {
            $dplRecord->setRelation('pendaftaranMbkm', $pendaftaran);
            $penilaianData = [
                'id' => $dplRecord->id,
                'jumlah_bimbingan_saat_dinilai' => $dplRecord->jumlah_bimbingan_saat_dinilai,
                'rata_rata_nilai' => (float) $dplRecord->rata_rata_nilai,
                'updated_at' => $dplRecord->updated_at?->toISOString(),
                'mata_kuliahs' => $dplRecord->mataKuliahs->map(fn ($mk) => [
                    'id' => $mk->id,
                    'mata_kuliah_id' => $mk->mata_kuliah_id,
                    'kode_mk' => $mk->kode_mk,
                    'nama_mk' => $mk->nama_mk,
                    'sks' => (int) $mk->sks,
                    'job_description' => $mk->job_description,
                    'nilai' => (float) $mk->nilai,
                ])->values()->all(),
            ];
        }

        return response()->json([
            'success' => true,
            'data' => [
                'pendaftaran_mbkm_id' => $pendaftaran->id,
                'jenis_pendaftaran' => $pendaftaran->jenis_pendaftaran ?? 'mbkm',
                'nim' => $pendaftaran->nim,
                'nama_lengkap' => $pendaftaran->nama_lengkap,
                'program_studi' => $pendaftaran->programStudi?->nama ?? 'Teknologi Informasi',
                'mitra_magang' => $pendaftaran->mitra?->nama ?? $pendaftaran->mitra_magang_text ?? '-',
                'posisi_magang' => $pendaftaran->posisi_magang ?? '-',
                'tahun_ajaran' => $pendaftaran->tahun_ajaran,
                'periode_akademik_id' => $pendaftaran->periode_akademik_id,
                'bimbingan_count' => $bimbinganCount,
                'min_bimbingan' => 8,
                'is_unlocked' => $isUnlocked,
                'is_periode_aktif' => $isPeriodeAktif,
                'can_edit' => $canEdit,
                'mata_kuliah_konversi' => $mataKuliahs,
                'penilaian_dpl' => $penilaianData,
            ],
        ]);
    }

    public function storeDpl(Request $request, int $pendaftaranId): JsonResponse
    {
        $user = $request->user();
        $pendaftaran = PendaftaranMbkm::withCount('bimbingans')->findOrFail($pendaftaranId);

        $isAdmin = $user->hasRole('Admin');
        if (! $isAdmin && (int) $pendaftaran->dpl_id !== (int) $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Anda bukan Dosen Pembimbing Lapangan (DPL) untuk mahasiswa ini.',
            ], Response::HTTP_FORBIDDEN);
        }

        if (! $isAdmin && $pendaftaran->isCapstone() && ! $user->hasRole('Tim Capstone', 'Ketua Capstone')) {
            return response()->json([
                'success' => false,
                'message' => 'Penilaian DPL mahasiswa Capstone hanya dapat dilakukan oleh dosen DPL yang memiliki role Tim Capstone / Ketua Capstone.',
            ], Response::HTTP_FORBIDDEN);
        }

        $bimbinganCount = (int) ($pendaftaran->bimbingans_count ?? 0);
        if ($bimbinganCount < 8) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_DPL_BIMBINGAN_KURANG',
                'message' => "Penilaian DPL baru dapat dibuka setelah mahasiswa melaksanakan minimal 8 kali bimbingan (tercatat: {$bimbinganCount} sesi).",
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $validated = $request->validate([
            'nilai_mata_kuliahs' => ['required', 'array', 'min:1'],
            'nilai_mata_kuliahs.*.kode_mk' => ['required', 'string'],
            'nilai_mata_kuliahs.*.nama_mk' => ['required', 'string'],
            'nilai_mata_kuliahs.*.sks' => ['nullable', 'integer'],
            'nilai_mata_kuliahs.*.mata_kuliah_id' => ['nullable', 'integer'],
            'nilai_mata_kuliahs.*.job_description' => ['nullable', 'string'],
            'nilai_mata_kuliahs.*.nilai' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        $scores = array_map(fn ($m) => (float) $m['nilai'], $validated['nilai_mata_kuliahs']);
        $rataRata = count($scores) > 0 ? round(array_sum($scores) / count($scores), 2) : 0;

        $record = DB::transaction(function () use ($pendaftaran, $user, $validated) {
            $dpl = PenilaianDpl::updateOrCreate(
                ['pendaftaran_mbkm_id' => $pendaftaran->id],
                [
                    'periode_akademik_id' => $pendaftaran->periode_akademik_id,
                    'dpl_id' => $user->id,
                ]
            );

            foreach ($validated['nilai_mata_kuliahs'] as $mk) {
                $mkId = $mk['mata_kuliah_id'] ?? null;
                if (! $mkId && ! empty($mk['kode_mk'])) {
                    $mkId = \App\Models\MataKuliah::where('kode', $mk['kode_mk'])->value('id');
                }
                PenilaianDplMataKuliah::updateOrCreate(
                    [
                        'penilaian_dpl_id' => $dpl->id,
                        'mata_kuliah_id' => $mkId,
                    ],
                    [
                        'job_description' => $mk['job_description'] ?? null,
                        'nilai' => (float) $mk['nilai'],
                    ]
                );
            }

            return $dpl->load('mataKuliahs');
        });

        $record->setRelation('pendaftaranMbkm', $pendaftaran);

        return response()->json([
            'success' => true,
            'message' => 'Penilaian DPL berhasil disimpan.',
            'data' => [
                'id' => $record->id,
                'jumlah_bimbingan_saat_dinilai' => $record->jumlah_bimbingan_saat_dinilai,
                'rata_rata_nilai' => (float) $record->rata_rata_nilai,
                'mata_kuliahs' => $record->mataKuliahs->map(fn ($mk) => [
                    'kode_mk' => $mk->kode_mk,
                    'nama_mk' => $mk->nama_mk,
                    'nilai' => (float) $mk->nilai,
                ]),
            ],
        ]);
    }

    public function rekapKetua(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->hasRole('Ketua Tim MBKM')) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Ketua Tim MBKM yang memiliki hak akses ke Rekap Nilai Akhir.',
            ], Response::HTTP_FORBIDDEN);
        }

        $isAllTahunAjaran = $request->filled('tahun_ajaran')
            && in_array(strtolower(trim((string) $request->input('tahun_ajaran'))), ['semua', 'semua tahun ajaran', 'all'], true);
        $periode = $isAllTahunAjaran ? null : $this->resolvePeriode($request);

        $query = PendaftaranMbkm::mbkm()->with([
            'user.mahasiswa',
            'programStudi',
            'mitra',
            'dpl',
            'picVerifikator',
            'pengujiSemhas',
            'penilaianSupervisor.mataKuliahs',
            'penilaianDpl.mataKuliahs',
            'penilaianSemhas.mataKuliahs',
            'periodeAkademik',
            'rkm.items',
        ])
            ->withCount('bimbingans')
            ->where('status', 'Terverifikasi')
            ->whereHas('rkm', fn ($rq) => $rq->where('status', 'Disetujui'));

        if ($periode) {
            $query->where('periode_akademik_id', $periode->id);
        }

        if ($request->filled('prodi') && ! in_array($request->input('prodi'), ['Semua', 'Semua Prodi'], true)) {
            $prodi = $request->input('prodi');
            $query->whereHas('programStudi', function ($q) use ($prodi) {
                $q->where('nama', $prodi)->orWhere('kode', $prodi);
            });
        }

        if ($request->filled('search')) {
            $search = trim($request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('posisi_magang', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u->where('nama', 'like', "%{$search}%")->orWhere('nim_nip', 'like', "%{$search}%"))
                    ->orWhereHas('user.mahasiswa', fn ($m) => $m->where('nim', 'like', "%{$search}%"))
                    ->orWhereHas('mitra', fn ($mq) => $mq->where('nama', 'like', "%{$search}%"))
                    ->orWhereHas('dpl', fn ($dq) => $dq->where('nama', 'like', "%{$search}%"))
                    ->orWhereHas('pengujiSemhas', fn ($pq) => $pq->where('nama', 'like', "%{$search}%"));
            });
        }

        $students = $query->orderBy('id', 'desc')->get();

        $studentList = $students->map(function (PendaftaranMbkm $p) {
            $rekap = $this->hitungRekapMahasiswa($p, false);

            return [
                'pendaftaran_mbkm_id' => $p->id,
                'nim' => $p->nim,
                'nama_lengkap' => $p->nama_lengkap,
                'program_studi' => $p->programStudi?->nama ?? 'Teknologi Informasi',
                'mitra_magang' => $p->mitra?->nama ?? $p->mitra_magang_text ?? '-',
                'posisi_magang' => $p->posisi_magang ?? '-',
                'tahun_ajaran' => $p->tahun_ajaran,
                'periode_akademik_id' => $p->periode_akademik_id,
                'pic_verifikator' => $p->picVerifikator?->nama ?? '-',
                'dpl' => $p->dpl?->nama ?? '-',
                'penguji_semhas' => $p->pengujiSemhas?->nama ?? '-',
                'nama_supervisor' => $rekap['nama_supervisor'] ?? '-',
                'rata_rata_supervisor' => $rekap['rata_rata_supervisor'],
                'rata_rata_dpl' => $rekap['rata_rata_dpl'],
                'rata_rata_penguji' => $rekap['rata_rata_penguji'],
                'rata_rata_nilai_akhir' => $rekap['rata_rata_nilai_akhir'],
                'komponen_terisi' => $rekap['komponen_terisi'],
                'status_kelengkapan' => $rekap['status_kelengkapan'],
            ];
        });

        if ($request->filled('status_kelengkapan') && ! in_array($request->input('status_kelengkapan'), ['Semua', 'Semua Status'], true)) {
            $filterStatus = $request->input('status_kelengkapan');
            $studentList = $studentList->filter(function ($item) use ($filterStatus) {
                if ($filterStatus === 'Lengkap') {
                    return $item['status_kelengkapan'] === 'Lengkap';
                }
                if ($filterStatus === 'Sebagian' || $filterStatus === 'Sebagian / Proses') {
                    return $item['status_kelengkapan'] === 'Sebagian';
                }
                if ($filterStatus === 'Belum Dinilai') {
                    return $item['status_kelengkapan'] === 'Belum Dinilai';
                }

                return true;
            })->values();
        }

        $totalMhs = $studentList->count();
        $lengkapCount = $studentList->where('status_kelengkapan', 'Lengkap')->count();
        $sebagianCount = $studentList->where('status_kelengkapan', 'Sebagian')->count();
        $belumCount = $studentList->where('status_kelengkapan', 'Belum Dinilai')->count();

        $completedAverages = $studentList->pluck('rata_rata_nilai_akhir')->filter(fn ($v) => $v !== null)->values()->all();
        $rataRataGlobal = count($completedAverages) > 0 ? round(array_sum($completedAverages) / count($completedAverages), 2) : 0;

        return response()->json([
            'success' => true,
            'statistics' => [
                'total_mahasiswa' => $totalMhs,
                'lengkap_count' => $lengkapCount,
                'sebagian_count' => $sebagianCount,
                'belum_dinilai_count' => $belumCount,
                'rata_rata_akhir_global' => $rataRataGlobal,
            ],
            'data' => $studentList->values()->all(),
        ]);
    }

    public function showRekapKetua(Request $request, int $pendaftaranId): JsonResponse
    {
        $user = $request->user();

        if (! $user->hasRole('Ketua Tim MBKM')) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Ketua Tim MBKM yang memiliki hak akses ke detail Rekap Nilai Akhir.',
            ], Response::HTTP_FORBIDDEN);
        }

        $pendaftaran = PendaftaranMbkm::with([
            'user.mahasiswa',
            'programStudi',
            'mitra',
            'dpl.dosen',
            'picVerifikator',
            'pengujiSemhas.dosen',
            'periodeAkademik',
            'penilaianSupervisor.mataKuliahs',
            'penilaianDpl.mataKuliahs',
            'penilaianSemhas.mataKuliahs',
            'pengajuanSemhas',
            'rkm.items.jobdesks',
        ])->withCount('bimbingans')->findOrFail($pendaftaranId);

        $rekap = $this->hitungRekapMahasiswa($pendaftaran);
        $semhas = $pendaftaran->pengajuanSemhas;
        $penilaianSemhas = $pendaftaran->penilaianSemhas;

        $berkasSemhas = [
            'laporan_akhir' => [
                'nama' => $semhas?->laporan_akhir_name ?: ($semhas?->laporan_akhir_path ? basename($semhas->laporan_akhir_path) : null),
                'stream_url' => $semhas?->id ? url("/api/v1/semhas/{$semhas->id}/file/laporan_akhir") : null,
                'download_url' => $semhas?->id ? url("/api/v1/semhas/{$semhas->id}/file/laporan_akhir?mode=download") : null,
            ],
            'logbook_fb07' => [
                'nama' => $semhas?->logbook_fb07_name ?: ($semhas?->logbook_fb07_path ? basename($semhas->logbook_fb07_path) : null),
                'stream_url' => $semhas?->id ? url("/api/v1/semhas/{$semhas->id}/file/logbook_fb07") : null,
                'download_url' => $semhas?->id ? url("/api/v1/semhas/{$semhas->id}/file/logbook_fb07?mode=download") : null,
            ],
            'nilai_supervisor' => [
                'nama' => $semhas?->nilai_supervisor_name ?: ($semhas?->nilai_supervisor_path ? basename($semhas->nilai_supervisor_path) : null),
                'stream_url' => $semhas?->id ? url("/api/v1/semhas/{$semhas->id}/file/nilai_supervisor") : null,
                'download_url' => $semhas?->id ? url("/api/v1/semhas/{$semhas->id}/file/nilai_supervisor?mode=download") : null,
            ],
        ];

        $jadwalSemhas = [
            'jadwal_tanggal' => $semhas?->jadwal_tanggal ? (is_string($semhas->jadwal_tanggal) ? $semhas->jadwal_tanggal : $semhas->jadwal_tanggal->format('Y-m-d')) : null,
            'jadwal_waktu_mulai' => $semhas?->jadwal_waktu_mulai,
            'jadwal_waktu_selesai' => $semhas?->jadwal_waktu_selesai,
            'jadwal_lokasi' => $semhas?->jadwal_lokasi,
        ];

        $rincianSemhas = null;
        if ($penilaianSemhas) {
            $rincianSemhas = [
                'nilai_kelengkapan_laporan' => (float) $penilaianSemhas->nilai_kelengkapan_laporan,
                'deskripsi_kelengkapan_laporan' => $penilaianSemhas->deskripsi_kelengkapan_laporan,
                'nilai_slide' => (float) $penilaianSemhas->nilai_slide,
                'deskripsi_slide' => $penilaianSemhas->deskripsi_slide,
                'nilai_cara_presentasi' => (float) $penilaianSemhas->nilai_cara_presentasi,
                'deskripsi_cara_presentasi' => $penilaianSemhas->deskripsi_cara_presentasi,
                'nilai_tanya_jawab' => (float) $penilaianSemhas->nilai_tanya_jawab,
                'deskripsi_tanya_jawab' => $penilaianSemhas->deskripsi_tanya_jawab,
                'nilai_presentasi' => (float) $penilaianSemhas->nilai_presentasi,
                'mata_kuliahs' => $penilaianSemhas->mataKuliahs->map(fn ($mk) => [
                    'kode_mk' => $mk->kode_mk,
                    'nama_mk' => $mk->nama_mk,
                    'nilai_mata_kuliah' => (float) $mk->nilai_mata_kuliah,
                    'nilai_presentasi' => (float) $mk->nilai_presentasi,
                    'nilai_total' => (float) $mk->nilai_total,
                ]),
            ];
        }

        return response()->json([
            'success' => true,
            'data' => [
                'pendaftaran_mbkm_id' => $pendaftaran->id,
                'nim' => $pendaftaran->nim,
                'nama_lengkap' => $pendaftaran->nama_lengkap,
                'program_studi' => $pendaftaran->programStudi?->nama ?? 'Teknologi Informasi',
                'mitra_magang' => $pendaftaran->mitra?->nama ?? $pendaftaran->mitra_magang_text ?? '-',
                'posisi_magang' => $pendaftaran->posisi_magang ?? '-',
                'tahun_ajaran' => $pendaftaran->tahun_ajaran,
                'periode_akademik_id' => $pendaftaran->periode_akademik_id,
                'pic_verifikator' => $pendaftaran->picVerifikator?->nama ?? '-',
                'nama_supervisor' => $rekap['nama_supervisor'] ?? '-',
                'dpl' => [
                    'nama' => $pendaftaran->dpl?->nama ?? '-',
                    'nip' => $pendaftaran->dpl?->dosen?->nip ?? $pendaftaran->dpl?->nim_nip ?? '-',
                    'bimbingan_count' => (int) ($pendaftaran->bimbingans_count ?? 0),
                ],
                'penguji_semhas' => [
                    'nama' => $pendaftaran->pengujiSemhas?->nama ?? '-',
                    'nip' => $pendaftaran->pengujiSemhas?->dosen?->nip ?? $pendaftaran->pengujiSemhas?->nim_nip ?? '-',
                ],
                'jadwal_semhas' => $jadwalSemhas,
                'berkas_semhas' => $berkasSemhas,
                'rekap' => $rekap,
                'rincian_semhas' => $rincianSemhas,
            ],
        ]);
    }

    public function my(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->hasRole('Mahasiswa')) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya mahasiswa yang dapat mengakses halaman ini.',
            ], Response::HTTP_FORBIDDEN);
        }

        $periode = $request->filled('periode_akademik_id') ? null : $this->resolvePeriode($request);

        $query = PendaftaranMbkm::with([
            'programStudi',
            'mitra',
            'dpl',
            'picVerifikator',
            'pengujiSemhas',
            'pengajuanSemhas',
            'penilaianSupervisor.mataKuliahs',
            'penilaianDpl.mataKuliahs',
            'penilaianSemhas.mataKuliahs',
            'rkm.items.jobdesks',
            'periodeAkademik',
        ])
            ->withCount('bimbingans')
            ->where('user_id', $user->id)
            ->where('status', 'Terverifikasi');

        if ($request->filled('periode_akademik_id')) {
            $query->where('periode_akademik_id', $request->input('periode_akademik_id'));
        } elseif ($periode) {
            $query->where('periode_akademik_id', $periode->id);
        }

        $pendaftaran = $query->latest('id')->first();

        if (! $pendaftaran) {
            return response()->json([
                'success' => true,
                'data' => null,
            ]);
        }

        $rekap = $this->hitungRekapMahasiswa($pendaftaran);
        $semhas = $pendaftaran->pengajuanSemhas;
        $jadwalTanggal = $semhas?->jadwal_tanggal ? (is_string($semhas->jadwal_tanggal) ? $semhas->jadwal_tanggal : $semhas->jadwal_tanggal->format('Y-m-d')) : null;

        $isCapstone = $pendaftaran->isCapstone();
        $isNilaiReleased = $isCapstone ? (bool) ($rekap['is_nilai_released'] ?? false) : true;
        $mataKuliahsPayload = $rekap['mata_kuliahs'];
        if ($isCapstone && ! $isNilaiReleased) {
            $mataKuliahsPayload = array_map(fn ($mk) => array_merge($mk, [
                'nilai_dpl' => null,
                'nilai_akhir' => null,
            ]), $mataKuliahsPayload);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'pendaftaran_mbkm_id' => $pendaftaran->id,
                'jenis_pendaftaran' => $pendaftaran->jenis_pendaftaran ?? 'mbkm',
                'nim' => $pendaftaran->nim,
                'nama_lengkap' => $pendaftaran->nama_lengkap,
                'program_studi' => $pendaftaran->programStudi?->nama ?? 'Teknologi Informasi',
                'mitra_magang' => $pendaftaran->mitra?->nama ?? $pendaftaran->mitra_magang_text ?? '-',
                'posisi_magang' => $pendaftaran->posisi_magang ?? '-',
                'tahun_ajaran' => $pendaftaran->tahun_ajaran,
                'periode_akademik_id' => $pendaftaran->periode_akademik_id,
                'pic_verifikator' => $pendaftaran->picVerifikator?->nama ?? '-',
                'dpl' => $pendaftaran->dpl?->nama ?? '-',
                'penguji_semhas' => $pendaftaran->pengujiSemhas?->nama ?? '-',
                'jadwal_tanggal' => $jadwalTanggal,
                'jadwal_semhas' => [
                    'jadwal_tanggal' => $jadwalTanggal,
                    'jadwal_waktu_mulai' => $semhas?->jadwal_waktu_mulai,
                    'jadwal_waktu_selesai' => $semhas?->jadwal_waktu_selesai,
                    'jadwal_lokasi' => $semhas?->jadwal_lokasi,
                ],
                'nama_supervisor' => $rekap['nama_supervisor'] ?? '-',
                'komponen_terisi' => $rekap['komponen_terisi'],
                'status_kelengkapan' => $rekap['status_kelengkapan'],
                'is_nilai_released' => $isNilaiReleased,
                'syarat_capstone' => $rekap['syarat_capstone'] ?? null,
                'sudah_nilai_supervisor' => $rekap['sudah_nilai_supervisor'],
                'sudah_nilai_dpl' => $rekap['sudah_nilai_dpl'],
                'sudah_nilai_penguji' => $rekap['sudah_nilai_penguji'],
                'rata_rata_supervisor' => $rekap['rata_rata_supervisor'],
                'rata_rata_dpl' => $isNilaiReleased ? $rekap['rata_rata_dpl'] : null,
                'rata_rata_penguji' => $rekap['rata_rata_penguji'],
                'rata_rata_nilai_akhir' => $isNilaiReleased ? $rekap['rata_rata_nilai_akhir'] : null,
                'mata_kuliahs' => $mataKuliahsPayload,
            ],
        ]);
    }
}
