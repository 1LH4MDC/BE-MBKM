<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Dosen;
use App\Models\PendaftaranMbkm;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlottingController extends Controller
{
    public function dosenList(Request $request): JsonResponse
    {
        $query = Dosen::with(['user.roles', 'programStudi']);

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('nip', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u->where('nama', 'like', "%{$search}%"));
            });
        }

        if ($request->filled('prodi_id')) {
            $query->where('program_studi_id', $request->input('prodi_id'));
        }

        $isUnpaginated = $request->input('paginate') === 'false' || $request->boolean('all');
        $paginator = null;

        if ($isUnpaginated) {
            $dosens = $query->get();
        } else {
            $perPage = min(max((int) $request->input('per_page', 10), 1), 100);
            $paginator = $query->paginate($perPage);
            $dosens = collect($paginator->items());
        }

        $userIds = $dosens->map(fn ($d) => $d->user?->id)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $picCounts = [];
        $dplCounts = [];
        $pengujiCounts = [];

        if (! empty($userIds)) {
            $baseQuery = PendaftaranMbkm::query();
            if ($request->filled('periode_id') || $request->filled('periode_akademik_id')) {
                $baseQuery->where('periode_akademik_id', $request->input('periode_id') ?? $request->input('periode_akademik_id'));
            } elseif ($request->filled('tahun_ajaran') && $request->input('tahun_ajaran') !== 'Semua Tahun Ajaran') {
                $ta = trim((string) $request->input('tahun_ajaran'));
                $parts = preg_split('/\s+/', $ta);
                $th = $parts[0] ?? null;
                $sem = $parts[1] ?? null;
                $baseQuery->whereHas('periodeAkademik', function ($p) use ($th, $sem, $ta) {
                    if ($th && $sem) {
                        $p->where('tahun_ajaran', $th)->where('semester', $sem);
                    } else {
                        $p->where('tahun_ajaran', $ta);
                    }
                });
            }

            $picCounts = (clone $baseQuery)
                ->whereIn('pic_verifikator_id', $userIds)
                ->toBase()
                ->selectRaw('pic_verifikator_id, COUNT(*) as total')
                ->groupBy('pic_verifikator_id')
                ->pluck('total', 'pic_verifikator_id')
                ->all();

            $dplCounts = (clone $baseQuery)
                ->whereIn('dpl_id', $userIds)
                ->toBase()
                ->selectRaw('dpl_id, COUNT(*) as total')
                ->groupBy('dpl_id')
                ->pluck('total', 'dpl_id')
                ->all();

            $pengujiCounts = (clone $baseQuery)
                ->whereIn('penguji_semhas_id', $userIds)
                ->toBase()
                ->selectRaw('penguji_semhas_id, COUNT(*) as total')
                ->groupBy('penguji_semhas_id')
                ->pluck('total', 'penguji_semhas_id')
                ->all();
        }

        $formatDosen = function ($dosen) use ($picCounts, $dplCounts, $pengujiCounts) {
            $user = $dosen->user;
            $uid = $user?->id;
            $picCount = $uid !== null ? (int) ($picCounts[$uid] ?? 0) : 0;
            $dplCount = $uid !== null ? (int) ($dplCounts[$uid] ?? 0) : 0;
            $pengujiCount = $uid !== null ? (int) ($pengujiCounts[$uid] ?? 0) : 0;

            return [
                'id' => $user?->id,
                'dosen_id' => $dosen->id,
                'nama' => $user?->nama,
                'nip' => $dosen->nip,
                'program_studi' => $dosen->programStudi?->nama,
                'program_studi_id' => $dosen->program_studi_id,
                'roles' => $user?->roles->pluck('name') ?? [],
                'beban_bimbingan' => [
                    'pic_verifikator' => $picCount,
                    'dpl' => $dplCount,
                    'penguji_semhas' => $pengujiCount,
                    'total' => $picCount + $dplCount + $pengujiCount,
                ],
            ];
        };

        if ($isUnpaginated) {
            return response()->json([
                'success' => true,
                'data' => $dosens->map($formatDosen),
                'pagination' => null,
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => $dosens->map($formatDosen),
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

    public function tahap1Pic(Request $request): JsonResponse
    {
        $query = PendaftaranMbkm::mbkm()->with(['programStudi', 'picVerifikator.dosen', 'periodeAkademik', 'rkm']);

        if ($request->filled('status_plotting') && $request->input('status_plotting') !== 'Semua') {
            if ($request->input('status_plotting') === 'Sudah Di-plot') {
                $query->whereNotNull('pic_verifikator_id');
            } elseif ($request->input('status_plotting') === 'Belum Di-plot') {
                $query->whereNull('pic_verifikator_id');
            }
        }

        if ($request->filled('prodi') && $request->input('prodi') !== 'Semua Prodi') {
            $prodi = $request->input('prodi');
            $query->whereHas('programStudi', function ($p) use ($prodi) {
                $p->where('nama', $prodi)->orWhere('kode', $prodi);
            });
        }

        $query->filterTahunAjaran($request);

        $query->orderByRaw('CASE WHEN pic_verifikator_id IS NULL THEN 0 ELSE 1 END ASC')
            ->orderBy('id', 'desc');

        $mapPendaftaran = function ($p) {
            $status = empty($p->pic_verifikator_id) && $p->status === 'Terverifikasi'
                ? 'Menunggu Verifikasi'
                : $p->status;

            $isPicLocked = ! empty($p->pic_verifikator_id) && (
                in_array($p->status, ['Terverifikasi', 'Disetujui', 'Ditolak']) ||
                ($p->rkm?->status === 'Disetujui')
            );

            return [
                'id' => $p->id,
                'nim' => $p->nim,
                'nama_lengkap' => $p->nama_lengkap,
                'program_studi' => $p->programStudi?->nama,
                'mitra_magang' => $p->mitra_magang_text,
                'posisi_magang' => $p->posisi_magang,
                'tahun_ajaran' => $p->tahun_ajaran ?: ($p->periodeAkademik?->nama_lengkap ?? ''),
                'periode_akademik_id' => $p->periode_akademik_id,
                'periode_akademik' => $p->periodeAkademik,
                'status_pendaftaran' => $status,
                'status' => $status,
                'rkm_status' => $p->rkm?->status ?? 'Belum Mengajukan',
                'is_plotted_pic' => (bool) $p->is_plotted_pic,
                'is_pic_locked' => (bool) $isPicLocked,
                'pic_verifikator_id' => $p->pic_verifikator_id,
                'pic_verifikator' => $p->picVerifikator ? [
                    'id' => $p->picVerifikator->id,
                    'nama' => $p->picVerifikator->nama,
                    'nip' => $p->picVerifikator->nim_nip ?? $p->picVerifikator->dosen?->nip,
                ] : null,
                'pic_verifikator_nama' => $p->picVerifikator?->nama,
            ];
        };

        if ($request->input('paginate') === 'false' || $request->boolean('all')) {
            return response()->json([
                'success' => true,
                'data' => $query->get()->map($mapPendaftaran),
                'pagination' => null,
            ]);
        }

        $perPage = min(max((int) $request->input('per_page', 10), 1), 100);
        $paginator = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => collect($paginator->items())->map($mapPendaftaran),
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

    public function storeTahap1Pic(Request $request): JsonResponse
    {
        $data = $request->validate([
            'pendaftaran_mbkm_id' => ['required', 'exists:pendaftaran_mbkms,id'],
            'pic_verifikator_id' => ['required', 'exists:users,id'],
        ]);

        $pendaftaran = PendaftaranMbkm::with('rkm')->findOrFail($data['pendaftaran_mbkm_id']);

        $isVerifiedOrDecided = in_array($pendaftaran->status, ['Terverifikasi', 'Disetujui', 'Ditolak'])
            || $pendaftaran->rkm?->status === 'Disetujui';

        if (! empty($pendaftaran->pic_verifikator_id) && $isVerifiedOrDecided && (int) $pendaftaran->pic_verifikator_id !== (int) $data['pic_verifikator_id']) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_PLOTTING_PIC_LOCKED',
                'message' => 'PIC Verifikator tidak dapat diubah karena pendaftaran mahasiswa sudah diverifikasi.',
                'errors' => [
                    'pic_verifikator_id' => ['PIC Verifikator tidak dapat diubah karena pendaftaran mahasiswa sudah diverifikasi.'],
                ],
            ], 422);
        }

        $pendaftaran->update([
            'pic_verifikator_id' => $data['pic_verifikator_id'],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Plotting PIC Verifikator berhasil disimpan!',
        ]);
    }

    public function tahap2DplPenguji(Request $request): JsonResponse
    {
        $query = PendaftaranMbkm::mbkm()->with(['programStudi', 'picVerifikator.dosen', 'dpl.dosen', 'pengujiSemhas.dosen', 'rkm', 'periodeAkademik', 'pengajuanSemhas'])
            ->withCount('bimbingans')
            ->where('status', 'Terverifikasi')
            ->whereHas('rkm', fn ($q) => $q->where('status', 'Disetujui'));

        if ($request->filled('prodi') && $request->input('prodi') !== 'Semua Prodi') {
            $prodi = $request->input('prodi');
            $query->whereHas('programStudi', function ($p) use ($prodi) {
                $p->where('nama', $prodi)->orWhere('kode', $prodi);
            });
        }

        $query->filterTahunAjaran($request);

        $query->orderBy('id', 'desc');

        $mapTahap2 = function ($p) {
            $semhas = $p->pengajuanSemhas;
            $statusSemhas = $semhas?->status_kelayakan ?? 'Belum Mengajukan';
            $isOverride = (bool) ($semhas?->is_override_ketua ?? false);
            $isEligibleSemhas = (bool) ($p->sudah_isi_kuisioner && ($statusSemhas === 'Layak Semhas' || $statusSemhas === 'Layak (Override Ketua)' || $isOverride));
            $bimbinganCount = (int) ($p->bimbingans_count ?? 0);

            $isDplLocked = ! empty($p->dpl_id) && (
                $p->rkm?->status === 'Disetujui' ||
                $bimbinganCount > 0 ||
                ! empty($p->pengajuanSemhas)
            );
            $isPengujiLocked = ! empty($p->penguji_semhas_id);

            return [
                'id' => $p->id,
                'nim' => $p->nim,
                'nama_lengkap' => $p->nama_lengkap,
                'program_studi' => $p->programStudi?->nama,
                'mitra_magang' => $p->mitra_magang_text,
                'posisi_magang' => $p->posisi_magang,
                'tahun_ajaran' => $p->tahun_ajaran ?: ($p->periodeAkademik?->nama_lengkap ?? ''),
                'periode_akademik_id' => $p->periode_akademik_id,
                'periode_akademik' => $p->periodeAkademik,
                'status_pendaftaran' => $p->status,
                'status' => $p->status,
                'status_rkm' => $p->rkm?->status,
                'is_plotted_pic' => (bool) $p->is_plotted_pic,
                'pic_verifikator_id' => $p->pic_verifikator_id,
                'pic_verifikator' => $p->picVerifikator ? [
                    'id' => $p->picVerifikator->id,
                    'nama' => $p->picVerifikator->nama,
                    'nip' => $p->picVerifikator->nim_nip ?? $p->picVerifikator->dosen?->nip,
                ] : null,
                'pic_verifikator_nama' => $p->picVerifikator?->nama,
                'is_plotted_dpl' => ! is_null($p->dpl_id),
                'is_plotted_penguji' => ! is_null($p->penguji_semhas_id),
                'is_dpl_locked' => (bool) $isDplLocked,
                'is_penguji_locked' => (bool) $isPengujiLocked,
                'is_plotted_dpl_penguji' => (bool) $p->is_plotted_dpl_penguji,
                'sudah_isi_kuisioner' => (bool) $p->sudah_isi_kuisioner,
                'kuisioner_submitted_at' => $p->kuisioner_submitted_at?->toISOString(),
                'status_kelayakan_semhas' => $statusSemhas,
                'status_kelayakan' => $statusSemhas,
                'is_override_ketua' => $isOverride,
                'is_eligible_semhas' => $isEligibleSemhas,
                'bimbingan_count' => $bimbinganCount,
                'total_bimbingan' => $bimbinganCount,
                'dpl' => $p->dpl ? [
                    'id' => $p->dpl->id,
                    'nama' => $p->dpl->nama,
                    'nip' => $p->dpl->nim_nip ?? $p->dpl->dosen?->nip,
                ] : null,
                'penguji_semhas' => $p->pengujiSemhas ? [
                    'id' => $p->pengujiSemhas->id,
                    'nama' => $p->pengujiSemhas->nama,
                    'nip' => $p->pengujiSemhas->nim_nip ?? $p->pengujiSemhas->dosen?->nip,
                ] : null,
            ];
        };

        if ($request->input('paginate') === 'false' || $request->boolean('all')) {
            return response()->json([
                'success' => true,
                'data' => $query->get()->map($mapTahap2),
                'pagination' => null,
            ]);
        }

        $perPage = min(max((int) $request->input('per_page', 10), 1), 100);
        $paginator = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => collect($paginator->items())->map($mapTahap2),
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

    public function storeTahap2DplPenguji(Request $request): JsonResponse
    {
        if (! $request->filled('pendaftaran_mbkm_id') && $request->filled('pendaftaran_id')) {
            $request->merge(['pendaftaran_mbkm_id' => $request->input('pendaftaran_id')]);
        }
        if (! $request->filled('penguji_semhas_id') && $request->filled('penguji_id')) {
            $request->merge(['penguji_semhas_id' => $request->input('penguji_id')]);
        }

        $data = $request->validate([
            'pendaftaran_mbkm_id' => ['required', 'exists:pendaftaran_mbkms,id'],
            'dpl_id' => ['nullable', 'exists:users,id'],
            'penguji_semhas_id' => ['nullable', 'exists:users,id'],
        ]);

        if (empty($data['dpl_id']) && empty($data['penguji_semhas_id'])) {
            return response()->json([
                'success' => false,
                'message' => 'Pilih Dosen Pembimbing Lapangan (DPL) atau Dosen Penguji Semhas.',
            ], 422);
        }

        $pendaftaran = PendaftaranMbkm::with(['rkm.rkpDokumen', 'pengajuanSemhas'])->findOrFail($data['pendaftaran_mbkm_id']);

        if ($pendaftaran->status !== 'Terverifikasi' || $pendaftaran->rkm?->status !== 'Disetujui') {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_PLOTTING_TAHAP2_PRECONDITION_FAILED',
                'message' => 'Plotting hanya dapat diproses setelah pendaftaran Terverifikasi dan RKM Disetujui.',
            ], 422);
        }

        if (! empty($pendaftaran->dpl_id) && ! empty($data['dpl_id']) && (int) $data['dpl_id'] !== (int) $pendaftaran->dpl_id) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_PLOTTING_DPL_LOCKED',
                'message' => 'DPL tidak dapat diubah karena sudah ditetapkan pada mahasiswa yang RKM-nya telah disetujui.',
                'errors' => [
                    'dpl_id' => ['DPL tidak dapat diubah karena sudah ditetapkan pada mahasiswa yang RKM-nya telah disetujui.'],
                ],
            ], 422);
        }

        if (! empty($pendaftaran->penguji_semhas_id) && ! empty($data['penguji_semhas_id']) && (int) $data['penguji_semhas_id'] !== (int) $pendaftaran->penguji_semhas_id) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_PLOTTING_PENGUJI_LOCKED',
                'message' => 'Dosen Penguji Semhas yang sudah ditetapkan tidak dapat diubah kembali.',
                'errors' => [
                    'penguji_semhas_id' => ['Dosen Penguji Semhas yang sudah ditetapkan tidak dapat diubah kembali.'],
                ],
            ], 422);
        }

        $targetDplId = $data['dpl_id'] ?? $pendaftaran->dpl_id;
        $targetPengujiId = array_key_exists('penguji_semhas_id', $data) && ! empty($data['penguji_semhas_id'])
            ? $data['penguji_semhas_id']
            : $pendaftaran->penguji_semhas_id;

        if (! empty($data['penguji_semhas_id'])) {
            if (empty($targetDplId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Mahasiswa harus di-plotting Dosen Pembimbing Lapangan (DPL) terlebih dahulu sebelum memilih Penguji Semhas.',
                ], 422);
            }

            if ((int) $targetDplId === (int) $data['penguji_semhas_id']) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'ERR_PLOTTING_DPL_EQUALS_PENGUJI',
                    'message' => 'Dosen Pembimbing Lapangan (DPL) tidak boleh merangkap sebagai Dosen Penguji Semhas untuk mahasiswa bimbingannya sendiri.',
                    'errors' => [
                        'penguji_semhas_id' => ['Penguji Semhas harus dosen yang berbeda dari DPL.'],
                    ],
                ], 422);
            }

            if (! $pendaftaran->sudah_isi_kuisioner) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'ERR_PLOTTING_KUISIONER_BELUM_DIISI',
                    'message' => 'Mahasiswa wajib menyelesaikan Kuesioner Evaluasi sebelum dapat di-plotting Dosen Penguji Semhas.',
                    'errors' => [
                        'penguji_semhas_id' => ['Mahasiswa belum mengisi kuisioner evaluasi MBKM.'],
                    ],
                ], 422);
            }

            $semhas = $pendaftaran->pengajuanSemhas;
            $isEligibleSemhas = $semhas && (
                $semhas->status_kelayakan === 'Layak Semhas' ||
                $semhas->status_kelayakan === 'Layak (Override Ketua)' ||
                $semhas->is_override_ketua
            );

            if (! $isEligibleSemhas) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'ERR_PLOTTING_SEMHAS_BELUM_LAYAK',
                    'message' => 'Mahasiswa belum memenuhi syarat kelayakan Semhas dari PIC atau Ketua Tim MBKM.',
                    'errors' => [
                        'penguji_semhas_id' => ['Mahasiswa belum berstatus Layak Semhas.'],
                    ],
                ], 422);
            }
        }

        $pendaftaran->update([
            'dpl_id' => $targetDplId,
            'penguji_semhas_id' => $targetPengujiId,
        ]);

        if (! empty($data['dpl_id']) && $pendaftaran->rkm?->rkpDokumen) {
            $dplUser = User::with('dosen')->find($data['dpl_id']);
            if ($dplUser) {
                $pendaftaran->rkm->rkpDokumen->update([
                    'nama_dpl' => $dplUser->nama,
                    'nip_dpl' => $dplUser->nim_nip ?? $dplUser->dosen?->nip,
                ]);
            }
        }

        $msg = ! empty($data['dpl_id']) && empty($data['penguji_semhas_id'])
            ? 'Plotting Dosen Pembimbing Lapangan (DPL) berhasil disimpan!'
            : 'Plotting Dosen Penguji Semhas berhasil disimpan!';

        return response()->json([
            'success' => true,
            'message' => $msg,
        ]);
    }
}
