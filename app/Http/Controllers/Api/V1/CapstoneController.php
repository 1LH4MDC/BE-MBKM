<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CapstoneUjianTulis;
use App\Models\KuisionerJawaban;
use App\Models\KuisionerSesi;
use App\Models\PaketKonversi;
use App\Models\PendaftaranMbkm;
use App\Models\PeriodeAkademik;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CapstoneController extends Controller
{
    private function resolvePeriode(Request $request): ?PeriodeAkademik
    {
        $periodeId = $request->input('periode_akademik_id')
            ?? $request->input('periode_id')
            ?? $request->query('periode_akademik_id')
            ?? $request->query('periode_id');

        if (! empty($periodeId) && is_numeric($periodeId)) {
            return PeriodeAkademik::find((int) $periodeId);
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
            ?? PeriodeAkademik::orderByDesc('id')->first();
    }

    /**
     * Resolve dosen PIC/DPL Capstone yang valid (memiliki role Tim Capstone / Ketua Capstone)
     * secara read-only tanpa memicu query UPDATE pada endpoint GET.
     *
     * @return array{0: ?int, 1: ?User}
     */
    private function resolveValidCapstonePlotting(PendaftaranMbkm $rec): array
    {
        $effectiveUser = $rec->picVerifikator ?? $rec->dpl;
        $effectiveId = $rec->pic_verifikator_id ?? $rec->dpl_id;

        if ($effectiveId && $effectiveUser && $effectiveUser->hasRole('Tim Capstone', 'Ketua Capstone')) {
            return [(int) $effectiveId, $effectiveUser];
        }

        return [null, null];
    }

    /**
     * Sanitasi plotting hanya untuk satu record pada titik mutasi (tanpa full-table scan).
     */
    private function sanitizeSingleCapstonePlotting(PendaftaranMbkm $rec): void
    {
        if (empty($rec->pic_verifikator_id) && empty($rec->dpl_id)) {
            return;
        }

        $rec->loadMissing(['picVerifikator.roles', 'dpl.roles']);
        [$validId] = $this->resolveValidCapstonePlotting($rec);

        if ($validId === null) {
            $rec->update([
                'pic_verifikator_id' => null,
                'dpl_id' => null,
            ]);
            $rec->unsetRelation('picVerifikator');
            $rec->unsetRelation('dpl');
        } elseif ((int) $rec->pic_verifikator_id !== $validId || (int) $rec->dpl_id !== $validId) {
            $rec->update([
                'pic_verifikator_id' => $validId,
                'dpl_id' => $validId,
            ]);
        }
    }

    public function dashboard(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasRole('Ketua Capstone', 'Tim Capstone', 'Admin')) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki hak akses ke Dashboard Capstone.',
            ], 403);
        }

        $requestedRole = trim((string) (
            $request->input('active_role')
            ?? $request->query('active_role')
            ?? $request->query('role')
            ?? $request->header('X-Active-Role')
            ?? ''
        ));
        $normalizedRole = strtolower($requestedRole);
        $isKetuaScope = ($user->hasRole('Ketua Capstone') || $user->hasRole('Admin')) && $normalizedRole !== 'tim capstone';

        $periode = $this->resolvePeriode($request);
        if (! $periode) {
            return response()->json([
                'success' => false,
                'message' => 'Periode akademik tidak ditemukan.',
            ], 404);
        }

        $capstoneQuery = PendaftaranMbkm::capstone()
            ->without(['user.mahasiswa', 'user'])
            ->with([
                'programStudi',
                'mitra',
                'picVerifikator.roles',
                'dpl.roles',
                'rkm.items',
                'penilaianDpl.mataKuliahs',
            ])
            ->withCount('bimbingans')
            ->where('periode_akademik_id', $periode->id);

        if (! $isKetuaScope) {
            $capstoneQuery->where(function ($q) use ($user) {
                $q->where('pic_verifikator_id', $user->id)
                    ->orWhere('dpl_id', $user->id);
            });
        }

        $allCapstone = $capstoneQuery->get();

        $totalPendaftar = $allCapstone->count();
        $tahapPortofolio = $allCapstone->where('tahap_capstone', 'seleksi_portofolio')->count();
        $tahapUjian = $allCapstone->where('tahap_capstone', 'ujian_tulis')->count();
        $diterimaList = $allCapstone->filter(fn (PendaftaranMbkm $p) => $p->tahap_capstone === 'diterima' || $p->status === 'Terverifikasi')->values();
        $diterimaCount = $diterimaList->count();
        $ditolakCount = $allCapstone->filter(fn (PendaftaranMbkm $p) => $p->tahap_capstone === 'ditolak' || $p->status === 'Ditolak')->count();

        $rkmDisetujui = 0;
        $rkmMenunggu = 0;
        $rkmPerbaikan = 0;
        $rkmBelumAjukan = 0;
        $nilaiLengkapCount = 0;
        $nilaiAkhirList = [];
        $bimbinganMemenuhi = 0;

        foreach ($diterimaList as $p) {
            $rkmStatus = $p->rkm?->status;
            if (in_array($rkmStatus, ['Disetujui', 'Terverifikasi'], true)) {
                $rkmDisetujui++;
            } elseif (in_array($rkmStatus, ['Diajukan', 'Menunggu Verifikasi'], true)) {
                $rkmMenunggu++;
            } elseif (in_array($rkmStatus, ['Perbaikan RKM', 'Perbaikan'], true)) {
                $rkmPerbaikan++;
            } else {
                $rkmBelumAjukan++;
            }

            if ((int) ($p->bimbingans_count ?? 0) >= 8) {
                $bimbinganMemenuhi++;
            }

            $rekap = $this->computeCapstoneRekap($p, false);
            if ($rekap['is_nilai_released'] && $rekap['rata_rata_nilai_akhir'] !== null) {
                $nilaiLengkapCount++;
                $nilaiAkhirList[] = $rekap['rata_rata_nilai_akhir'];
            }
        }

        $plottedPicOrDplCount = $allCapstone->filter(
            fn (PendaftaranMbkm $p) => $this->resolveValidCapstonePlotting($p)[0] !== null
        )->count();
        $belumPlottingCount = max(0, $totalPendaftar - $plottedPicOrDplCount);

        $myPlottedCapstone = $user->hasRole('Admin')
            ? $allCapstone->filter(fn (PendaftaranMbkm $p) => $this->resolveValidCapstonePlotting($p)[0] !== null)
            : $allCapstone->filter(fn (PendaftaranMbkm $p) => $this->resolveValidCapstonePlotting($p)[0] === (int) $user->id);

        $seleksiPortofolioMenunggu = $myPlottedCapstone->filter(
            fn (PendaftaranMbkm $p) => ($p->tahap_capstone === 'seleksi_portofolio' || empty($p->tahap_capstone))
                && in_array($p->status, ['Menunggu Verifikasi', 'Menunggu'], true)
        )->count();

        $ujianTulisMenunggu = $myPlottedCapstone->filter(
            fn (PendaftaranMbkm $p) => $p->tahap_capstone === 'ujian_tulis' && $p->status !== 'Terverifikasi'
        )->count();

        $myVerifikasiRkmMenunggu = $myPlottedCapstone->filter(
            fn (PendaftaranMbkm $p) => ($p->tahap_capstone === 'diterima' || $p->status === 'Terverifikasi')
                && in_array($p->rkm?->status, ['Diajukan', 'Menunggu Verifikasi'], true)
        )->count();

        $perbaikanOrDitolakCount = $allCapstone->filter(
            fn (PendaftaranMbkm $p) => in_array($p->status, ['Perbaikan', 'Ditolak'], true) || $p->tahap_capstone === 'ditolak'
        )->count();

        $sebaranProdi = $allCapstone
            ->groupBy(fn (PendaftaranMbkm $p) => $p->programStudi?->nama ?? 'Lainnya')
            ->map(function (Collection $group, string $prodiNama) use ($totalPendaftar) {
                $jumlah = $group->count();

                return [
                    'program_studi' => $prodiNama,
                    'jumlah' => $jumlah,
                    'total' => $jumlah,
                    'persentase' => $totalPendaftar > 0 ? round(($jumlah / $totalPendaftar) * 100, 1) : 0.0,
                ];
            })
            ->sortByDesc('jumlah')
            ->values()
            ->all();

        $activeMitraGroups = $diterimaList->whereNotNull('mitra_id')->groupBy('mitra_id');
        $ringkasanMitra = $activeMitraGroups->map(function (Collection $students, $mitraId) {
            $first = $students->first();
            $jumlah = $students->count();
            $plottingLengkap = $students->filter(
                fn (PendaftaranMbkm $p) => $this->resolveValidCapstonePlotting($p)[0] !== null
            )->count();
            $rkmApproved = $students->filter(
                fn (PendaftaranMbkm $p) => in_array($p->rkm?->status, ['Disetujui', 'Terverifikasi'], true)
            )->count();

            return [
                'mitra_id' => (int) $mitraId,
                'nama_mitra' => $first->mitra?->nama ?? $first->mitra_magang_text ?? '-',
                'jumlah_mahasiswa' => $jumlah,
                'plotting_lengkap_count' => $plottingLengkap,
                'plotting_persen' => $jumlah > 0 ? round(($plottingLengkap / $jumlah) * 100, 1) : 0.0,
                'rkm_disetujui_count' => $rkmApproved,
            ];
        })->sortBy([
            ['jumlah_mahasiswa', 'desc'],
            ['nama_mitra', 'asc'],
        ])->values()->all();

        $distribusiMitra = collect($ringkasanMitra)->map(fn (array $m) => [
            'mitra' => $m['nama_mitra'],
            'total' => $m['jumlah_mahasiswa'],
        ])->values()->all();

        $rataRataNilaiAkhir = count($nilaiAkhirList) > 0
            ? round(array_sum($nilaiAkhirList) / count($nilaiAkhirList), 2)
            : null;
        $nilaiLengkapPersen = $rkmDisetujui > 0 ? round(($nilaiLengkapCount / $rkmDisetujui) * 100, 1) : 0.0;
        $lolosPortoCount = $tahapUjian + $diterimaCount;
        $lolosPortoPersen = $totalPendaftar > 0 ? round(($lolosPortoCount / $totalPendaftar) * 100, 1) : 0.0;

        $sesi = KuisionerSesi::where('periode_akademik_id', $periode->id)->first();
        $rawSesiStatus = $sesi?->status ?? 'draft';
        $statusSesiLabel = match ($rawSesiStatus) {
            'published' => 'Dibuka (Dipublikasikan)',
            'closed' => 'Ditutup',
            default => 'Draf',
        };

        $diterimaUserIds = $diterimaList->pluck('user_id')->filter()->unique()->values();
        $respondedUserIds = $diterimaUserIds->isNotEmpty()
            ? KuisionerJawaban::where('tahun_ajaran_id', $periode->id)
                ->whereIn('mahasiswa_user_id', $diterimaUserIds)
                ->pluck('mahasiswa_user_id')
                ->unique()
            : collect();

        $sudahMengisiKuisioner = $diterimaList->filter(
            fn (PendaftaranMbkm $p) => (bool) $p->sudah_isi_kuisioner || $respondedUserIds->contains($p->user_id)
        )->count();
        $belumMengisiKuisioner = max(0, $diterimaCount - $sudahMengisiKuisioner);
        $persentasePartisipasi = $diterimaCount > 0 ? round(($sudahMengisiKuisioner / $diterimaCount) * 100, 1) : 0.0;

        return response()->json([
            'success' => true,
            'data' => [
                'periode' => [
                    'id' => $periode->id,
                    'tahun_ajaran' => $periode->nama_lengkap,
                    'is_active' => (bool) $periode->is_aktif,
                ],
                'is_ketua_scope' => $isKetuaScope,
                'summary' => [
                    'total_pendaftar' => $totalPendaftar,
                    'seleksi_portofolio' => $tahapPortofolio,
                    'menuju_ujian_tulis' => $tahapUjian,
                    'diterima' => $diterimaCount,
                    'perbaikan_atau_ditolak' => $perbaikanOrDitolakCount,
                    'rkm_menunggu_verifikasi' => $rkmMenunggu,
                    'rkm_disetujui' => $rkmDisetujui,
                    'sudah_plotting_dpl' => $plottedPicOrDplCount,
                ],
                'distribusi_prodi' => $sebaranProdi,
                'distribusi_mitra_penempatan' => $distribusiMitra,
                'kpi' => [
                    'mahasiswa_terdaftar' => $totalPendaftar,
                    'mahasiswa_terverifikasi' => $diterimaCount,
                    'mitra_aktif' => count($ringkasanMitra),
                    'lolos_portofolio_count' => $lolosPortoCount,
                    'lolos_portofolio_persen' => $lolosPortoPersen,
                    'total_pendaftar' => $totalPendaftar,
                    'seleksi_portofolio_count' => $tahapPortofolio,
                    'ujian_tulis_count' => $tahapUjian,
                    'diterima_count' => $diterimaCount,
                    'ditolak_count' => $ditolakCount,
                    'rkm_disetujui_count' => $rkmDisetujui,
                    'rkm_menunggu_count' => $rkmMenunggu,
                    'dpl_terplot_count' => $plottedPicOrDplCount,
                    'dpl_belum_plot_count' => $belumPlottingCount,
                    'nilai_lengkap_count' => $nilaiLengkapCount,
                    'nilai_total_target' => $rkmDisetujui,
                    'nilai_lengkap_persen' => $nilaiLengkapPersen,
                    'rata_rata_nilai_akhir' => $rataRataNilaiAkhir,
                ],
                'ringkasan_mitra' => $ringkasanMitra,
                'sebaran_prodi' => $sebaranProdi,
                'status_rkm' => [
                    'total' => $diterimaCount,
                    'disetujui' => $rkmDisetujui,
                    'menunggu' => $rkmMenunggu,
                    'perbaikan' => $rkmPerbaikan,
                    'belum_ajukan' => $rkmBelumAjukan,
                ],
                'kelengkapan_plotting' => [
                    'total' => $totalPendaftar,
                    'lengkap' => $plottedPicOrDplCount,
                    'sebagian' => 0,
                    'belum_diplot' => $belumPlottingCount,
                    'belum_pic' => $belumPlottingCount,
                    'belum_dpl' => $belumPlottingCount,
                ],
                'perlu_ditindaklanjuti' => [
                    'belum_plotting' => $belumPlottingCount,
                    'seleksi_portofolio_menunggu' => $seleksiPortofolioMenunggu,
                    'ujian_tulis_menunggu' => $ujianTulisMenunggu,
                    'verifikasi_rkm_menunggu' => $myVerifikasiRkmMenunggu,
                    'nilai_akhir_belum_lengkap' => max(0, $rkmDisetujui - $nilaiLengkapCount),
                ],
                'pipeline' => [
                    'pendaftaran' => $totalPendaftar,
                    'lolos_portofolio' => $lolosPortoCount,
                    'diterima' => $diterimaCount,
                    'rkm_disetujui' => $rkmDisetujui,
                    'bimbingan_memenuhi' => $bimbinganMemenuhi,
                    'nilai_lengkap' => $nilaiLengkapCount,
                ],
                'kuesioner' => [
                    'status_sesi' => $statusSesiLabel,
                    'total_target' => $diterimaCount,
                    'sudah_mengisi' => $sudahMengisiKuisioner,
                    'belum_mengisi' => $belumMengisiKuisioner,
                    'persentase_partisipasi' => $persentasePartisipasi,
                ],
            ],
        ]);
    }

    public function indexPendaftaran(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user || ! $user->hasRole('Ketua Capstone', 'Tim Capstone', 'Admin')) {
            return response()->json([
                'success' => true,
                'data' => [],
                'pagination' => null,
            ]);
        }

        if (! $user->hasRole('Tim Capstone', 'Ketua Capstone')) {
            return response()->json([
                'success' => true,
                'data' => [],
                'pagination' => null,
            ]);
        }

        $query = PendaftaranMbkm::capstone()->with([
            'user.mahasiswa',
            'programStudi',
            'mitra',
            'periodeAkademik',
            'pilihanMitras.mitra',
            'ujianTulis',
            'picVerifikator',
            'dpl',
            'rkm',
        ])->where(function ($q) use ($user) {
            $q->where('pic_verifikator_id', $user->id)
                ->orWhere(function ($sub) use ($user) {
                    $sub->whereNull('pic_verifikator_id')
                        ->where('dpl_id', $user->id);
                });
        });

        if ($request->filled('tahap_capstone') && ! in_array($request->input('tahap_capstone'), ['Semua', 'all'], true)) {
            $query->where('tahap_capstone', $request->input('tahap_capstone'));
        } elseif ($request->filled('tahap') && ! in_array($request->input('tahap'), ['Semua', 'all'], true)) {
            $query->where('tahap_capstone', $request->input('tahap'));
        }

        if ($request->filled('status') && ! in_array($request->input('status'), ['Semua', 'Semua Status'], true)) {
            $st = $request->input('status');
            if ($st === 'Perbaikan Berkas' || $st === 'Perbaikan Portofolio') {
                $st = 'Perbaikan';
            }
            $query->where('status', $st);
        }

        if ($request->filled('prodi_id')) {
            $query->where('program_studi_id', $request->input('prodi_id'));
        } elseif ($request->filled('prodi') && ! in_array($request->input('prodi'), ['Semua', 'Semua Prodi'], true)) {
            $prodi = $request->input('prodi');
            $query->whereHas('programStudi', fn ($p) => $p->where('nama', $prodi)->orWhere('kode', $prodi));
        }

        $query->filterTahunAjaran($request);

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('posisi_magang', 'like', "%{$search}%")
                    ->orWhere('role_pilihan_1', 'like', "%{$search}%")
                    ->orWhere('role_pilihan_2', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u->where('nama', 'like', "%{$search}%")->orWhere('nim_nip', 'like', "%{$search}%"))
                    ->orWhereHas('user.mahasiswa', fn ($m) => $m->where('nim', 'like', "%{$search}%"))
                    ->orWhereHas('mitra', fn ($m) => $m->where('nama', 'like', "%{$search}%"))
                    ->orWhereHas('pilihanMitras.mitra', fn ($m) => $m->where('nama', 'like', "%{$search}%"));
            });
        }

        $query->orderBy('id', 'desc');

        if ($request->input('paginate') === 'false' || $request->boolean('all')) {
            $records = $query->get();
            PendaftaranMbkm::preloadLinkWaDpl($records);

            return response()->json([
                'success' => true,
                'data' => $records,
                'pagination' => null,
            ]);
        }

        $perPage = min(max((int) $request->input('per_page', 10), 1), 100);
        $paginator = $query->paginate($perPage);
        $items = $paginator->items();
        PendaftaranMbkm::preloadLinkWaDpl($items);

        return response()->json([
            'success' => true,
            'data' => $items,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    public function showPendaftaran(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $pendaftaran = PendaftaranMbkm::capstone()->with([
            'user.mahasiswa',
            'programStudi',
            'mitra',
            'periodeAkademik',
            'pilihanMitras.mitra',
            'ujianTulis',
            'picVerifikator.roles',
            'dpl.roles',
            'rkm.items.jobdesks',
        ])->findOrFail($id);

        [$effectivePicId] = $this->resolveValidCapstonePlotting($pendaftaran);
        if (! $user || (int) $effectivePicId !== (int) $user->id) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_CAPSTONE_NOT_ASSIGNED_PIC',
                'message' => 'Hanya dosen PIC / DPL yang di-plotting pada mahasiswa ini yang dapat mengakses detail pendaftaran.',
            ], 403);
        }

        PendaftaranMbkm::preloadLinkWaDpl([$pendaftaran]);

        return response()->json([
            'success' => true,
            'data' => $pendaftaran,
        ]);
    }

    public function seleksiPortofolio(Request $request, int $id): JsonResponse
    {
        $pendaftaran = PendaftaranMbkm::capstone()->with(['pilihanMitras.mitra', 'ujianTulis', 'picVerifikator.roles', 'dpl.roles'])->findOrFail($id);
        $this->sanitizeSingleCapstonePlotting($pendaftaran);
        $user = $request->user();

        if (! $user->hasRole('Ketua Capstone', 'Tim Capstone', 'Admin')) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_CAPSTONE_FORBIDDEN',
                'message' => 'Anda tidak memiliki hak akses untuk memproses seleksi portofolio Capstone.',
            ], 403);
        }

        $effectivePicId = $pendaftaran->pic_verifikator_id ?? $pendaftaran->dpl_id;
        if (empty($effectivePicId)) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_CAPSTONE_NOT_PLOTTED',
                'message' => 'Mahasiswa ini belum di-plotting PIC & DPL oleh Ketua Capstone.',
            ], 422);
        }

        if ((int) $effectivePicId !== (int) $user->id) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_CAPSTONE_NOT_ASSIGNED_PIC',
                'message' => 'Hanya dosen PIC / DPL yang di-plotting pada mahasiswa ini yang dapat memproses seleksi portofolio.',
            ], 403);
        }

        if ($pendaftaran->status === 'Terverifikasi' || $pendaftaran->tahap_capstone === 'diterima') {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_CAPSTONE_ALREADY_ACCEPTED',
                'message' => 'Pendaftaran Capstone ini sudah berstatus Diterima dan terkunci permanen.',
            ], 422);
        }

        if ($pendaftaran->tahap_capstone && $pendaftaran->tahap_capstone !== 'seleksi_portofolio') {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_CAPSTONE_INVALID_STAGE',
                'message' => 'Seleksi portofolio hanya dapat dilakukan pada tahap Seleksi Portofolio.',
            ], 422);
        }

        $data = $request->validate([
            'keputusan' => ['required', 'in:Lolos,Perbaikan,Ditolak'],
            'catatan' => ['nullable', 'string', 'required_if:keputusan,Perbaikan', 'required_if:keputusan,Ditolak'],
            'lampiran_revisi' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'file_revisi' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ]);

        return DB::transaction(function () use ($pendaftaran, $data, $request, $user) {
            $updateData = [
                'catatan' => $data['catatan'] ?? null,
                'verified_by' => $user->id,
                'verified_at' => now(),
            ];

            if ($data['keputusan'] === 'Lolos') {
                $updateData['tahap_capstone'] = 'ujian_tulis';
                $updateData['status'] = 'Menunggu Verifikasi';
                if ($pendaftaran->lampiran_revisi_path && Storage::disk('public')->exists($pendaftaran->lampiran_revisi_path)) {
                    Storage::disk('public')->delete($pendaftaran->lampiran_revisi_path);
                }
                $updateData['lampiran_revisi_path'] = null;

                CapstoneUjianTulis::firstOrCreate(['pendaftaran_mbkm_id' => $pendaftaran->id]);
            } elseif ($data['keputusan'] === 'Perbaikan') {
                $updateData['tahap_capstone'] = 'seleksi_portofolio';
                $updateData['status'] = 'Perbaikan';
                $lampiranFile = $request->file('lampiran_revisi') ?? $request->file('file_revisi');
                if ($lampiranFile) {
                    if ($pendaftaran->lampiran_revisi_path && Storage::disk('public')->exists($pendaftaran->lampiran_revisi_path)) {
                        Storage::disk('public')->delete($pendaftaran->lampiran_revisi_path);
                    }
                    $origName = $lampiranFile->getClientOriginalName();
                    $ext = $lampiranFile->getClientOriginalExtension();
                    $fileName = 'revisi_capstone_'.time().'_'.Str::slug(pathinfo($origName, PATHINFO_FILENAME)).'.'.$ext;
                    $updateData['lampiran_revisi_path'] = $lampiranFile->storeAs('pendaftaran-revisi', $fileName, 'public');
                }
            } else {
                $updateData['tahap_capstone'] = 'ditolak';
                $updateData['status'] = 'Ditolak';
            }

            $pendaftaran->update($updateData);

            $msg = match ($data['keputusan']) {
                'Lolos' => 'Portofolio dinyatakan Lolos. Mahasiswa dilanjutkan ke tahap Ujian Tulis.',
                'Perbaikan' => 'Catatan perbaikan portofolio berhasil dikirim ke mahasiswa.',
                default => 'Pendaftaran Capstone dinyatakan Ditolak.',
            };

            return response()->json([
                'success' => true,
                'message' => $msg,
                'data' => $pendaftaran->fresh(['programStudi', 'mitra', 'periodeAkademik', 'pilihanMitras.mitra', 'ujianTulis', 'rkm']),
            ]);
        });
    }

    public function storeNilaiUjian(Request $request, int $id): JsonResponse
    {
        $pendaftaran = PendaftaranMbkm::capstone()->with(['pilihanMitras.mitra', 'ujianTulis', 'picVerifikator.roles', 'dpl.roles'])->findOrFail($id);
        $this->sanitizeSingleCapstonePlotting($pendaftaran);
        $user = $request->user();

        if (! $user->hasRole('Ketua Capstone', 'Tim Capstone', 'Admin')) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_CAPSTONE_FORBIDDEN',
                'message' => 'Anda tidak memiliki hak akses untuk menginput nilai ujian tulis Capstone.',
            ], 403);
        }

        $effectivePicId = $pendaftaran->pic_verifikator_id ?? $pendaftaran->dpl_id;
        if (empty($effectivePicId)) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_CAPSTONE_NOT_PLOTTED',
                'message' => 'Mahasiswa ini belum di-plotting PIC & DPL oleh Ketua Capstone.',
            ], 422);
        }

        if ((int) $effectivePicId !== (int) $user->id) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_CAPSTONE_NOT_ASSIGNED_PIC',
                'message' => 'Hanya dosen PIC / DPL yang di-plotting pada mahasiswa ini yang dapat menginput nilai ujian tulis.',
            ], 403);
        }

        if ($pendaftaran->status === 'Terverifikasi' || $pendaftaran->tahap_capstone === 'diterima') {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_CAPSTONE_ALREADY_ACCEPTED',
                'message' => 'Nilai ujian tulis tidak dapat diubah karena mahasiswa sudah ditempatkan di mitra.',
            ], 422);
        }

        if ($pendaftaran->tahap_capstone !== 'ujian_tulis') {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_CAPSTONE_INVALID_STAGE',
                'message' => 'Input nilai ujian tulis hanya dapat dilakukan pada mahasiswa tahap Ujian Tulis.',
            ], 422);
        }

        $data = $request->validate([
            'nilai' => ['required', 'numeric', 'min:0', 'max:100'],
            'tanggal_ujian' => ['nullable', 'date'],
            'catatan' => ['nullable', 'string', 'max:1000'],
        ]);

        $ujian = CapstoneUjianTulis::updateOrCreate(
            ['pendaftaran_mbkm_id' => $pendaftaran->id],
            [
                'nilai' => (float) $data['nilai'],
                'tanggal_ujian' => $data['tanggal_ujian'] ?? now()->toDateString(),
                'catatan' => $data['catatan'] ?? null,
                'diinput_oleh' => $user->id,
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Nilai ujian tulis Capstone berhasil disimpan.',
            'data' => [
                'ujian_tulis' => $ujian,
                'pendaftaran' => $pendaftaran->fresh(['programStudi', 'mitra', 'periodeAkademik', 'pilihanMitras.mitra', 'ujianTulis']),
            ],
        ]);
    }

    public function storePenempatan(Request $request, int $id): JsonResponse
    {
        $pendaftaran = PendaftaranMbkm::capstone()->with(['pilihanMitras.mitra', 'ujianTulis', 'picVerifikator.roles', 'dpl.roles'])->findOrFail($id);
        $this->sanitizeSingleCapstonePlotting($pendaftaran);
        $user = $request->user();

        if (! $user->hasRole('Ketua Capstone', 'Tim Capstone', 'Admin')) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_CAPSTONE_FORBIDDEN',
                'message' => 'Anda tidak memiliki hak akses untuk menentukan penempatan mitra Capstone.',
            ], 403);
        }

        $effectivePicId = $pendaftaran->pic_verifikator_id ?? $pendaftaran->dpl_id;
        if (empty($effectivePicId)) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_CAPSTONE_NOT_PLOTTED',
                'message' => 'Mahasiswa ini belum di-plotting PIC & DPL oleh Ketua Capstone.',
            ], 422);
        }

        if ((int) $effectivePicId !== (int) $user->id) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_CAPSTONE_NOT_ASSIGNED_PIC',
                'message' => 'Hanya dosen PIC / DPL yang di-plotting pada mahasiswa ini yang dapat menentukan penempatan mitra.',
            ], 403);
        }

        if ($pendaftaran->status === 'Terverifikasi' || $pendaftaran->tahap_capstone === 'diterima') {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_CAPSTONE_ALREADY_ACCEPTED',
                'message' => 'Mahasiswa ini sudah diterima dan ditempatkan di mitra.',
            ], 422);
        }

        if ($pendaftaran->tahap_capstone !== 'ujian_tulis') {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_CAPSTONE_INVALID_STAGE',
                'message' => 'Penempatan mitra hanya dapat dilakukan pada mahasiswa tahap Ujian Tulis.',
            ], 422);
        }

        if (! $request->filled('keputusan') && $request->filled('mitra_id')) {
            $request->merge(['keputusan' => 'Diterima']);
        }

        if (! $request->filled('role_penempatan') && $request->filled('posisi_penempatan')) {
            $request->merge(['role_penempatan' => $request->input('posisi_penempatan')]);
        }
        if ($request->input('role_penempatan') === 'Lainnya' && $request->filled('role_penempatan_custom')) {
            $request->merge(['role_penempatan' => trim((string) $request->input('role_penempatan_custom'))]);
        }
        if ($request->filled('role_penempatan')) {
            $request->merge(['role_penempatan' => trim((string) $request->input('role_penempatan'))]);
        }

        $data = $request->validate([
            'keputusan' => ['required', 'in:Diterima,Ditolak'],
            'mitra_id' => ['required_if:keputusan,Diterima', 'nullable', 'integer', 'exists:mitras,id'],
            'role_penempatan' => ['required_if:keputusan,Diterima', 'nullable', 'string', 'max:100'],
            'nilai' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'tanggal_ujian' => ['nullable', 'date'],
            'catatan' => ['nullable', 'string', 'max:1000', 'required_if:keputusan,Ditolak'],
            'link_wa_grup' => ['nullable', 'string', 'max:255', 'required_if:keputusan,Diterima', 'url'],
        ], [
            'role_penempatan.required_if' => 'Role Penempatan Resmi wajib dipilih saat mahasiswa dinyatakan Diterima.',
            'role_penempatan.max' => 'Role Penempatan Resmi maksimal 100 karakter.',
            'link_wa_grup.required_if' => 'Link WhatsApp Group Koordinasi RKM wajib diisi saat mahasiswa dinyatakan Diterima.',
            'link_wa_grup.url' => 'Tautan grup WhatsApp harus berupa URL yang valid (contoh: https://chat.whatsapp.com/...).',
        ]);

        if ($data['keputusan'] === 'Ditolak') {
            $pendaftaran->update([
                'tahap_capstone' => 'ditolak',
                'status' => 'Ditolak',
                'catatan' => $data['catatan'] ?? null,
                'verified_by' => $user->id,
                'verified_at' => now(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Pendaftaran Capstone mahasiswa dinyatakan Ditolak.',
                'data' => $pendaftaran->fresh(['programStudi', 'mitra', 'periodeAkademik', 'pilihanMitras.mitra', 'ujianTulis']),
            ]);
        }

        $existingNilai = $pendaftaran->ujianTulis?->nilai;
        $submittedNilai = array_key_exists('nilai', $data) && $data['nilai'] !== null ? (float) $data['nilai'] : $existingNilai;

        if ($submittedNilai === null) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_CAPSTONE_NILAI_UJIAN_REQUIRED',
                'message' => 'Nilai ujian tulis wajib diisi sebelum menetapkan penempatan mitra mahasiswa.',
            ], 422);
        }

        $targetMitraId = (int) $data['mitra_id'];
        $rolePenempatan = trim((string) $data['role_penempatan']);

        $matchedPaket = PaketKonversi::where('program_studi_id', $pendaftaran->program_studi_id)
            ->get()
            ->first(fn ($p) => strcasecmp((string) $p->target_posisi, $rolePenempatan) === 0
                || strcasecmp((string) $p->nama_paket, $rolePenempatan) === 0
                || stripos((string) $p->target_posisi, $rolePenempatan) !== false
                || stripos((string) $p->nama_paket, $rolePenempatan) !== false);
        $isCustomRole = ! $matchedPaket;

        return DB::transaction(function () use ($pendaftaran, $data, $submittedNilai, $targetMitraId, $rolePenempatan, $isCustomRole, $user) {
            CapstoneUjianTulis::updateOrCreate(
                ['pendaftaran_mbkm_id' => $pendaftaran->id],
                [
                    'nilai' => $submittedNilai,
                    'tanggal_ujian' => $data['tanggal_ujian'] ?? $pendaftaran->ujianTulis?->tanggal_ujian ?? now()->toDateString(),
                    'catatan' => $data['catatan'] ?? $pendaftaran->ujianTulis?->catatan,
                    'role_penempatan' => $rolePenempatan,
                    'diinput_oleh' => $pendaftaran->ujianTulis?->diinput_oleh ?? $user->id,
                    'ditempatkan_oleh' => $user->id,
                    'ditempatkan_at' => now(),
                ]
            );

            $pendaftaranUpdate = [
                'mitra_id' => $targetMitraId,
                'posisi_magang' => $rolePenempatan,
                'is_custom_role' => $isCustomRole,
                'tahap_capstone' => 'diterima',
                'status' => 'Terverifikasi',
                'link_wa_grup' => $data['link_wa_grup'] ?? $pendaftaran->link_wa_grup,
                'catatan' => $data['catatan'] ?? $pendaftaran->catatan,
                'verified_by' => $user->id,
                'verified_at' => now(),
            ];

            // Simpan role lama ke role_pilihan_1 untuk data Capstone lama sebelum posisi_magang diubah ke role penempatan resmi
            if (empty($pendaftaran->getRawOriginal('role_pilihan_1')) && ! empty($pendaftaran->getRawOriginal('posisi_magang'))) {
                $pendaftaranUpdate['role_pilihan_1'] = $pendaftaran->getRawOriginal('posisi_magang');
            }

            $pendaftaran->update($pendaftaranUpdate);

            return response()->json([
                'success' => true,
                'message' => 'Mahasiswa berhasil diterima dan ditempatkan pada mitra serta role Capstone resmi.',
                'data' => $pendaftaran->fresh(['programStudi', 'mitra', 'periodeAkademik', 'pilihanMitras.mitra', 'ujianTulis', 'rkm']),
            ]);
        });
    }

    public function updateLinkWaGrup(Request $request, int $id): JsonResponse
    {
        $pendaftaran = PendaftaranMbkm::capstone()->with(['pilihanMitras.mitra', 'ujianTulis', 'picVerifikator.roles', 'dpl.roles'])->findOrFail($id);
        $this->sanitizeSingleCapstonePlotting($pendaftaran);
        $user = $request->user();

        if (! $user->hasRole('Ketua Capstone', 'Tim Capstone', 'Admin')) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_CAPSTONE_FORBIDDEN',
                'message' => 'Anda tidak memiliki hak akses untuk memperbarui tautan grup WhatsApp.',
            ], 403);
        }

        $effectivePicId = $pendaftaran->pic_verifikator_id ?? $pendaftaran->dpl_id;
        if ((int) $effectivePicId !== (int) $user->id && ! $user->hasRole('Admin')) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_CAPSTONE_NOT_ASSIGNED_PIC',
                'message' => 'Hanya dosen PIC / DPL yang di-plotting pada mahasiswa ini yang dapat memperbarui tautan grup WhatsApp.',
            ], 403);
        }

        $data = $request->validate([
            'link_wa_grup' => ['required', 'string', 'max:255', 'url'],
        ], [
            'link_wa_grup.required' => 'Link WhatsApp Group Koordinasi RKM wajib diisi.',
            'link_wa_grup.url' => 'Tautan grup WhatsApp harus berupa URL yang valid (contoh: https://chat.whatsapp.com/...).',
        ]);

        $pendaftaran->update([
            'link_wa_grup' => $data['link_wa_grup'],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Link WhatsApp Group Koordinasi RKM berhasil disimpan.',
            'data' => $pendaftaran->fresh(['programStudi', 'mitra', 'periodeAkademik', 'pilihanMitras.mitra', 'ujianTulis', 'rkm']),
        ]);
    }

    public function indexPlottingDpl(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasRole('Ketua Capstone', 'Admin')) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Ketua Capstone yang memiliki hak akses Plotting Mahasiswa Capstone.',
            ], 403);
        }

        $query = PendaftaranMbkm::capstone()->with([
            'user.mahasiswa',
            'programStudi',
            'mitra',
            'picVerifikator.dosen',
            'picVerifikator.roles',
            'dpl.dosen',
            'dpl.roles',
            'rkm',
            'periodeAkademik',
            'pilihanMitras.mitra',
            'ujianTulis',
        ])
            ->withCount('bimbingans');

        if ($request->filled('prodi') && ! in_array($request->input('prodi'), ['Semua', 'Semua Prodi'], true)) {
            $prodi = $request->input('prodi');
            $query->whereHas('programStudi', fn ($p) => $p->where('nama', $prodi)->orWhere('kode', $prodi));
        }

        $query->filterTahunAjaran($request);
        $query->orderBy('id', 'desc');

        $mapItem = function (PendaftaranMbkm $p) {
            $bimbinganCount = (int) ($p->bimbingans_count ?? 0);
            [$effectiveDosenId, $effectiveDosenUser] = $this->resolveValidCapstonePlotting($p);
            $isLocked = ! empty($effectiveDosenId)
                && ($bimbinganCount > 0 || in_array($p->status, ['Terverifikasi', 'Ditolak'], true));
            $pilihanNames = $p->pilihanMitras
                ->sortBy('urutan')
                ->map(fn ($pm) => $pm->mitra?->nama ?? $pm->nama_mitra)
                ->filter()
                ->values()
                ->all();
            $mitraNama = $p->mitra?->nama
                ?? $p->mitra_magang_text
                ?? (! empty($pilihanNames) ? implode(' / ', $pilihanNames) : '-');
            $rkmStatus = $p->rkm?->status ?? 'Belum Mengajukan';

            return [
                'id' => $p->id,
                'jenis_pendaftaran' => 'capstone',
                'tahap_capstone' => $p->tahap_capstone,
                'nim' => $p->nim,
                'nama_lengkap' => $p->nama_lengkap,
                'program_studi' => $p->programStudi?->nama,
                'mitra_magang' => $mitraNama,
                'mitra_penempatan' => $mitraNama,
                'pilihan_mitras' => $p->pilihanMitras,
                'posisi_magang' => $p->posisi_magang,
                'role_pilihan_1' => $p->role_pilihan_1,
                'role_pilihan_2' => $p->role_pilihan_2,
                'role_penempatan' => $p->role_penempatan,
                'tahun_ajaran' => $p->tahun_ajaran ?: ($p->periodeAkademik?->nama_lengkap ?? ''),
                'periode_akademik_id' => $p->periode_akademik_id,
                'status_pendaftaran' => $p->status,
                'status' => $p->status,
                'status_rkm' => $rkmStatus,
                'rkm_status' => $rkmStatus,
                'rkm_total_sks' => (int) ($p->rkm?->total_sks ?? 0),
                'is_plotted_pic' => ! is_null($effectiveDosenId),
                'is_pic_locked' => $isLocked,
                'pic_verifikator_id' => $effectiveDosenId,
                'pic_verifikator_nama' => $effectiveDosenUser?->nama,
                'pic_verifikator' => $effectiveDosenUser ? [
                    'id' => $effectiveDosenUser->id,
                    'nama' => $effectiveDosenUser->nama,
                    'nip' => $effectiveDosenUser->nim_nip ?? $effectiveDosenUser->dosen?->nip,
                ] : null,
                'is_plotted_dpl' => ! is_null($effectiveDosenId),
                'is_dpl_locked' => $isLocked,
                'bimbingan_count' => $bimbinganCount,
                'dpl_id' => $effectiveDosenId,
                'dpl_nama' => $effectiveDosenUser?->nama,
                'dpl' => $effectiveDosenUser ? [
                    'id' => $effectiveDosenUser->id,
                    'nama' => $effectiveDosenUser->nama,
                    'nip' => $effectiveDosenUser->nim_nip ?? $effectiveDosenUser->dosen?->nip,
                ] : null,
            ];
        };

        if ($request->input('paginate') === 'false' || $request->boolean('all')) {
            return response()->json([
                'success' => true,
                'data' => $query->get()->map($mapItem),
                'pagination' => null,
            ]);
        }

        $perPage = min(max((int) $request->input('per_page', 100), 1), 200);
        $paginator = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => collect($paginator->items())->map($mapItem),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    public function storePlottingDpl(Request $request, ?int $id = null): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasRole('Ketua Capstone', 'Admin')) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Ketua Capstone yang memiliki hak akses menyimpan Plotting Mahasiswa Capstone.',
            ], 403);
        }

        if ($id !== null && ! $request->filled('pendaftaran_mbkm_id')) {
            $request->merge(['pendaftaran_mbkm_id' => $id]);
        } elseif (! $request->filled('pendaftaran_mbkm_id') && $request->filled('pendaftaran_id')) {
            $request->merge(['pendaftaran_mbkm_id' => $request->input('pendaftaran_id')]);
        }

        $resolvedDosenId = $request->input('pic_verifikator_id')
            ?? $request->input('dpl_id')
            ?? $request->input('dosen_id');

        if ($resolvedDosenId !== null) {
            $request->merge(['dpl_id' => $resolvedDosenId]);
        }

        $data = $request->validate([
            'pendaftaran_mbkm_id' => ['required', 'exists:pendaftaran_mbkms,id'],
            'dpl_id' => ['required', 'exists:users,id'],
        ]);

        $targetDosen = User::with(['roles', 'dosen'])->findOrFail($data['dpl_id']);
        if (! $targetDosen->hasRole('Tim Capstone', 'Ketua Capstone')) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_PLOTTING_INVALID_CAPSTONE_ROLE',
                'message' => 'Dosen yang dipilih sebagai PIC & DPL harus memiliki role Tim Capstone atau Ketua Capstone.',
            ], 422);
        }

        $pendaftaran = PendaftaranMbkm::capstone()->with(['rkm.rkpDokumen'])->withCount('bimbingans')->findOrFail($data['pendaftaran_mbkm_id']);

        $currentDosenId = $pendaftaran->pic_verifikator_id ?? $pendaftaran->dpl_id;
        $currentDosen = $currentDosenId ? User::with('roles')->find($currentDosenId) : null;
        $currentDosenHasValidRole = $currentDosen && $currentDosen->hasRole('Tim Capstone', 'Ketua Capstone');

        $isLocked = ! empty($currentDosenId)
            && $currentDosenHasValidRole
            && ((int) $pendaftaran->bimbingans_count > 0 || in_array($pendaftaran->status, ['Terverifikasi', 'Ditolak'], true));
        if ($isLocked && (int) $data['dpl_id'] !== (int) $currentDosenId) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_PLOTTING_DPL_LOCKED',
                'message' => 'PIC & DPL tidak dapat diubah karena pendaftaran sudah selesai diverifikasi atau sesi bimbingan sudah berjalan.',
            ], 422);
        }

        $pendaftaran->update([
            'pic_verifikator_id' => $data['dpl_id'],
            'dpl_id' => $data['dpl_id'],
        ]);

        if ($pendaftaran->rkm?->rkpDokumen) {
            $pendaftaran->rkm->rkpDokumen->update([
                'nama_dpl' => $targetDosen->nama,
                'nip_dpl' => $targetDosen->nim_nip ?? $targetDosen->dosen?->nip,
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Plotting PIC Verifikator & DPL Capstone berhasil disimpan!',
        ]);
    }

    public function rekapNilaiAkhir(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->hasRole('Ketua Capstone', 'Tim Capstone', 'Admin')) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki hak akses ke Rekap Nilai Akhir Capstone.',
            ], 403);
        }

        $isAllTahunAjaran = $request->filled('tahun_ajaran')
            && in_array(strtolower(trim((string) $request->input('tahun_ajaran'))), ['semua', 'semua tahun ajaran', 'all'], true);
        $periode = $isAllTahunAjaran ? null : $this->resolvePeriode($request);

        $query = PendaftaranMbkm::capstone()->with([
            'user.mahasiswa',
            'programStudi',
            'mitra',
            'dpl',
            'penilaianDpl.mataKuliahs',
            'periodeAkademik',
            'ujianTulis',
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
            $query->whereHas('programStudi', fn ($q) => $q->where('nama', $prodi)->orWhere('kode', $prodi));
        }

        if ($request->filled('search')) {
            $search = trim($request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('posisi_magang', 'like', "%{$search}%")
                    ->orWhere('role_pilihan_1', 'like', "%{$search}%")
                    ->orWhere('role_pilihan_2', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u->where('nama', 'like', "%{$search}%")->orWhere('nim_nip', 'like', "%{$search}%"))
                    ->orWhereHas('user.mahasiswa', fn ($m) => $m->where('nim', 'like', "%{$search}%"))
                    ->orWhereHas('mitra', fn ($mq) => $mq->where('nama', 'like', "%{$search}%"))
                    ->orWhereHas('dpl', fn ($dq) => $dq->where('nama', 'like', "%{$search}%"));
            });
        }

        $students = $query->orderBy('id', 'desc')->get();

        $studentList = $students->map(function (PendaftaranMbkm $p) {
            $rekap = $this->computeCapstoneRekap($p, false);

            return [
                'pendaftaran_mbkm_id' => $p->id,
                'jenis_pendaftaran' => 'capstone',
                'nim' => $p->nim,
                'nama_lengkap' => $p->nama_lengkap,
                'program_studi' => $p->programStudi?->nama ?? 'Teknologi Informasi',
                'mitra_magang' => $p->mitra?->nama ?? '-',
                'posisi_magang' => $p->posisi_magang ?? '-',
                'role_pilihan_1' => $p->role_pilihan_1,
                'role_pilihan_2' => $p->role_pilihan_2,
                'role_penempatan' => $p->role_penempatan,
                'tahun_ajaran' => $p->tahun_ajaran,
                'periode_akademik_id' => $p->periode_akademik_id,
                'dpl' => $p->dpl?->nama ?? '-',
                'bimbingan_count' => $rekap['syarat_capstone']['bimbingan_count'],
                'min_bimbingan' => 8,
                'bimbingan_terpenuhi' => $rekap['syarat_capstone']['bimbingan_terpenuhi'],
                'sudah_isi_kuisioner' => $rekap['syarat_capstone']['sudah_isi_kuisioner'],
                'sudah_nilai_dpl' => $rekap['sudah_nilai_dpl'],
                'is_nilai_released' => $rekap['is_nilai_released'],
                'rata_rata_dpl' => $rekap['rata_rata_dpl'],
                'rata_rata_nilai_akhir' => $rekap['rata_rata_nilai_akhir'],
                'status_kelengkapan' => $rekap['status_kelengkapan'],
            ];
        });

        if ($request->filled('status_kelengkapan') && ! in_array($request->input('status_kelengkapan'), ['Semua', 'Semua Status'], true)) {
            $filterStatus = $request->input('status_kelengkapan');
            $studentList = $studentList->filter(fn ($item) => $item['status_kelengkapan'] === $filterStatus)->values();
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

    public function showRekapNilaiAkhir(int $pendaftaranId): JsonResponse
    {
        $pendaftaran = PendaftaranMbkm::capstone()->with([
            'user.mahasiswa',
            'programStudi',
            'mitra',
            'dpl.dosen',
            'periodeAkademik',
            'penilaianDpl.mataKuliahs',
            'pilihanMitras.mitra',
            'ujianTulis',
            'bimbingans',
            'rkm.items.jobdesks',
        ])->withCount('bimbingans')->findOrFail($pendaftaranId);

        PendaftaranMbkm::preloadLinkWaDpl([$pendaftaran]);

        $rekap = $this->computeCapstoneRekap($pendaftaran);

        return response()->json([
            'success' => true,
            'data' => [
                'pendaftaran_mbkm_id' => $pendaftaran->id,
                'jenis_pendaftaran' => 'capstone',
                'nim' => $pendaftaran->nim,
                'nama_lengkap' => $pendaftaran->nama_lengkap,
                'program_studi' => $pendaftaran->programStudi?->nama ?? 'Teknologi Informasi',
                'mitra_magang' => $pendaftaran->mitra?->nama ?? '-',
                'posisi_magang' => $pendaftaran->posisi_magang ?? '-',
                'role_pilihan_1' => $pendaftaran->role_pilihan_1,
                'role_pilihan_2' => $pendaftaran->role_pilihan_2,
                'role_penempatan' => $pendaftaran->role_penempatan,
                'tahun_ajaran' => $pendaftaran->tahun_ajaran,
                'periode_akademik_id' => $pendaftaran->periode_akademik_id,
                'dpl' => [
                    'nama' => $pendaftaran->dpl?->nama ?? '-',
                    'nip' => $pendaftaran->dpl?->dosen?->nip ?? $pendaftaran->dpl?->nim_nip ?? '-',
                    'bimbingan_count' => (int) ($pendaftaran->bimbingans_count ?? 0),
                ],
                'ujian_tulis' => $pendaftaran->ujianTulis,
                'rekap' => $rekap,
            ],
        ]);
    }

    private function computeCapstoneRekap(PendaftaranMbkm $pendaftaran, bool $includeJobdesks = true): array
    {
        $rkmItems = ($pendaftaran->rkm?->items ?? collect())->filter(function ($item) {
            return is_null($item->status_mk)
                || ! in_array(strtolower((string) $item->status_mk), ['drop', 'dropped'], true);
        })->values();

        $dpl = $pendaftaran->penilaianDpl;
        $sudahDpl = $dpl !== null;
        $dplMks = $dpl?->mataKuliahs ?? collect();

        $bimbinganCount = (int) ($pendaftaran->bimbingans_count ?? $pendaftaran->bimbingans()->count());
        $bimbinganTerpenuhi = $bimbinganCount >= 8;
        $kuisionerTerisi = (bool) $pendaftaran->sudah_isi_kuisioner;

        $mataKuliahResults = [];
        $nilaiAkhirList = [];

        foreach ($rkmItems as $item) {
            $jobDescription = '-';
            if ($includeJobdesks) {
                $jobdeskList = $item->jobdesks ? $item->jobdesks->pluck('deskripsi')->filter()->values()->all() : [];
                $jobDescription = ! empty($jobdeskList)
                    ? implode("\n", array_map(fn ($d, $i) => ($i + 1).". {$d}", $jobdeskList, array_keys($jobdeskList)))
                    : '-';
            }

            $nilaiDplRecord = $dplMks->firstWhere('mata_kuliah_id', $item->mata_kuliah_id)
                ?? $dplMks->firstWhere('kode_mk', $item->kode_mk);

            $valDpl = $nilaiDplRecord !== null ? (float) $nilaiDplRecord->nilai : null;
            if ($valDpl !== null) {
                $nilaiAkhirList[] = $valDpl;
            }

            $mataKuliahResults[] = [
                'mata_kuliah_id' => $item->mata_kuliah_id,
                'kode_mk' => $item->kode_mk,
                'nama_mk' => $item->nama_mk,
                'sks' => (int) $item->sks,
                'job_description' => $jobDescription,
                'nilai_dpl' => $valDpl,
                'nilai_akhir' => $valDpl,
            ];
        }

        $allMkScored = $rkmItems->isNotEmpty() && count($nilaiAkhirList) === $rkmItems->count();
        $isNilaiReleased = $bimbinganTerpenuhi && $kuisionerTerisi && $sudahDpl && $allMkScored;

        $rataRataDpl = $dpl?->rata_rata_nilai !== null ? (float) $dpl->rata_rata_nilai : null;
        $rataRataAkhir = $allMkScored ? round(array_sum($nilaiAkhirList) / count($nilaiAkhirList), 2) : $rataRataDpl;

        $statusKelengkapan = 'Belum Dinilai';
        if ($isNilaiReleased) {
            $statusKelengkapan = 'Lengkap';
        } elseif ($sudahDpl || $bimbinganTerpenuhi || $kuisionerTerisi) {
            $statusKelengkapan = 'Sebagian';
        }

        return [
            'status_kelengkapan' => $statusKelengkapan,
            'sudah_nilai_dpl' => $sudahDpl,
            'is_nilai_released' => $isNilaiReleased,
            'rata_rata_dpl' => $rataRataDpl,
            'rata_rata_nilai_akhir' => $rataRataAkhir,
            'syarat_capstone' => [
                'bimbingan_count' => $bimbinganCount,
                'min_bimbingan' => 8,
                'bimbingan_terpenuhi' => $bimbinganTerpenuhi,
                'sudah_isi_kuisioner' => $kuisionerTerisi,
                'nilai_dpl_terisi' => $sudahDpl && $allMkScored,
                'is_nilai_released' => $isNilaiReleased,
            ],
            'mata_kuliahs' => $mataKuliahResults,
        ];
    }
}
