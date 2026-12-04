<?php

namespace App\Http\Middleware;

use App\Models\PendaftaranMbkm;
use App\Support\MasterDataCache;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnsureRkmNotLocked
{
    public function handle(Request $request, Closure $next): Response
    {
        $pendaftaran = $request->attributes->get('verified_pendaftaran');

        if (! $pendaftaran instanceof PendaftaranMbkm) {
            $user = $request->user();

            if ($request->filled('pendaftaran_id')) {
                $pendaftaran = $user->pendaftaranMbkm()
                    ->without(['user.mahasiswa', 'user', 'mitra'])
                    ->where('id', $request->input('pendaftaran_id'))
                    ->first();
            } elseif ($request->filled('periode_id') || $request->filled('periode_akademik_id')) {
                $targetPeriodeId = $request->input('periode_id') ?? $request->input('periode_akademik_id');
                $pendaftaran = $user->pendaftaranMbkm()
                    ->without(['user.mahasiswa', 'user', 'mitra'])
                    ->where('periode_akademik_id', $targetPeriodeId)
                    ->latest()
                    ->first();
            } else {
                $activePeriodeId = MasterDataCache::getActivePeriodeId();
                $pendaftaran = $activePeriodeId !== null
                    ? $user->pendaftaranMbkm()
                        ->without(['user.mahasiswa', 'user', 'mitra'])
                        ->where('periode_akademik_id', $activePeriodeId)
                        ->latest()
                        ->first()
                    : null;

                if (! $pendaftaran) {
                    $pendaftaran = $user->pendaftaranMbkm()
                        ->without(['user.mahasiswa', 'user', 'mitra'])
                        ->latest()
                        ->first();
                }
            }

            if ($pendaftaran instanceof PendaftaranMbkm) {
                $request->attributes->set('verified_pendaftaran', $pendaftaran);
            }
        }

        $rkmStatus = $pendaftaran
            ? DB::table('rkms')->where('pendaftaran_mbkm_id', $pendaftaran->id)->value('status')
            : null;

        if ($rkmStatus === 'Disetujui') {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_RKM_LOCKED_APPROVED',
                'message' => 'Rencana Kegiatan Mahasiswa (RKM) Anda telah disetujui secara resmi oleh PIC Verifikator dan berada dalam status Terkunci (Read-Only). Anda tidak diperkenankan mengubah susunan mata kuliah, kompetensi, atau rincian jobdesk.',
                'errors' => null,
                'meta' => [
                    'timestamp' => now()->toIso8601String(),
                    'path' => $request->path(),
                    'rkm_status' => 'Disetujui',
                ],
            ], 403);
        }

        return $next($request);
    }
}
