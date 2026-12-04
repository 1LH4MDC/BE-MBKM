<?php

namespace App\Http\Middleware;

use App\Support\MasterDataCache;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePendaftaranTerverifikasi
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $usedFallback = false;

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
                $usedFallback = $pendaftaran !== null;
            }
        }

        if (! $pendaftaran || $pendaftaran->status !== 'Terverifikasi') {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_RKM_PENDAFTARAN_NOT_VERIFIED',
                'message' => 'Fitur RKM Belum Dapat Diakses. Anda baru dapat menyusun Rencana Kegiatan Mahasiswa (RKM) setelah Pendaftaran Anda dinyatakan Terverifikasi (Diterima).',
                'data' => [
                    'current_status' => $pendaftaran ? $pendaftaran->status : 'Belum Mendaftar',
                ],
            ], 403);
        }

        $request->attributes->set('verified_pendaftaran', $pendaftaran);
        $request->attributes->set('verified_pendaftaran_is_active_fallback', $usedFallback);

        return $next($request);
    }
}
