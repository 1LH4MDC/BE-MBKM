<?php

namespace App\Http\Middleware;

use App\Models\BimbinganMagang;
use App\Models\PendaftaranMbkm;
use App\Models\Rkm;
use App\Models\RkmJobdesk;
use App\Models\RkmMataKuliah;
use App\Models\SuratPengantar;
use App\Support\MasterDataCache;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnsureActivePeriode
{

    public function handle(Request $request, Closure $next, ?string $modelClass = null, ?string $routeParam = null): Response
    {

        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $next($request);
        }

        $activePeriodeId = MasterDataCache::getActivePeriodeId();
        if (! $activePeriodeId) {
            return $this->forbidden('Tidak ada Tahun Ajaran aktif saat ini. Seluruh data terkunci.');
        }

        $targetPeriodeId = $request->input('periode_akademik_id') ?? $request->input('periode_id') ?? $request->query('periode_akademik_id') ?? $request->query('periode_id');
        if (! empty($targetPeriodeId) && is_numeric($targetPeriodeId)) {
            if ((int) $targetPeriodeId !== $activePeriodeId) {
                return $this->forbidden();
            }
        }

        $rawTahun = $request->input('tahun_ajaran') ?? $request->query('tahun_ajaran');
        if (! empty($rawTahun) && is_string($rawTahun) && ! in_array(strtolower(trim($rawTahun)), ['semua', 'semua tahun ajaran', 'all'], true)) {
            $matchedIds = MasterDataCache::resolvePeriodeIdsFromLabel($rawTahun);

            if (! empty($matchedIds) && (int) $matchedIds[0] !== $activePeriodeId) {
                return $this->forbidden();
            }
        }

        $pId = $request->input('pendaftaran_mbkm_id') ?? $request->input('pendaftaran_id') ?? $request->query('pendaftaran_mbkm_id') ?? $request->query('pendaftaran_id');
        if (! empty($pId) && is_numeric($pId)) {
            $pPeriodeId = DB::table('pendaftaran_mbkms')
                ->where('id', (int) $pId)
                ->value('periode_akademik_id');
            if ($pPeriodeId && (int) $pPeriodeId !== $activePeriodeId) {
                return $this->forbidden();
            }
        }

        $rId = $request->input('rkm_id') ?? $request->query('rkm_id');
        if (! empty($rId) && is_numeric($rId)) {
            $rkmId = (int) $rId;
            $rkmRow = DB::table('rkms')
                ->where('id', $rkmId)
                ->orWhere('pendaftaran_mbkm_id', $rkmId)
                ->first(['periode_akademik_id', 'pendaftaran_mbkm_id']);
            $rkmPeriodeId = $rkmRow?->periode_akademik_id;
            if (! $rkmPeriodeId && $rkmRow?->pendaftaran_mbkm_id) {
                $rkmPeriodeId = DB::table('pendaftaran_mbkms')
                    ->where('id', $rkmRow->pendaftaran_mbkm_id)
                    ->value('periode_akademik_id');
            }
            if ($rkmPeriodeId && (int) $rkmPeriodeId !== $activePeriodeId) {
                return $this->forbidden();
            }
        }

        if ($modelClass && $routeParam && $request->route($routeParam)) {
            $fqcn = str_contains($modelClass, '\\') ? $modelClass : 'App\\Models\\'.$modelClass;
            if (class_exists($fqcn)) {
                $id = $request->route($routeParam);
                $itemPeriodeId = $this->resolveModelPeriodeId($fqcn, $id);

                if ($itemPeriodeId && (int) $itemPeriodeId !== $activePeriodeId) {
                    return $this->forbidden();
                }
            }
        }

        return $next($request);
    }

    private function resolveModelPeriodeId(string $fqcn, mixed $id): mixed
    {
        if ($fqcn === PendaftaranMbkm::class) {
            return DB::table('pendaftaran_mbkms')->where('id', $id)->value('periode_akademik_id');
        }

        if ($fqcn === SuratPengantar::class) {
            return DB::table('surat_pengantars')->where('id', $id)->value('periode_akademik_id');
        }

        if ($fqcn === Rkm::class) {
            $row = DB::table('rkms')->where('id', $id)->first(['periode_akademik_id', 'pendaftaran_mbkm_id'])
                ?? DB::table('rkms')->where('pendaftaran_mbkm_id', $id)->first(['periode_akademik_id', 'pendaftaran_mbkm_id']);

            if (! $row) {
                return null;
            }

            return $row->periode_akademik_id
                ?? ($row->pendaftaran_mbkm_id
                    ? DB::table('pendaftaran_mbkms')->where('id', $row->pendaftaran_mbkm_id)->value('periode_akademik_id')
                    : null);
        }

        $instance = $fqcn::query()->setEagerLoads([])->find($id);
        if (! $instance) {
            return null;
        }

        if (isset($instance->periode_akademik_id) && ! empty($instance->periode_akademik_id)) {
            return $instance->periode_akademik_id;
        }

        if ($instance instanceof RkmMataKuliah) {
            $rkmRow = DB::table('rkms')->where('id', $instance->rkm_id)->first(['periode_akademik_id', 'pendaftaran_mbkm_id']);

            return $rkmRow?->periode_akademik_id
                ?? ($rkmRow?->pendaftaran_mbkm_id
                    ? DB::table('pendaftaran_mbkms')->where('id', $rkmRow->pendaftaran_mbkm_id)->value('periode_akademik_id')
                    : null);
        }

        if ($instance instanceof RkmJobdesk) {
            $rkmId = DB::table('rkm_mata_kuliahs')->where('id', $instance->rkm_mata_kuliah_id)->value('rkm_id');
            $rkmRow = $rkmId ? DB::table('rkms')->where('id', $rkmId)->first(['periode_akademik_id', 'pendaftaran_mbkm_id']) : null;

            return $rkmRow?->periode_akademik_id
                ?? ($rkmRow?->pendaftaran_mbkm_id
                    ? DB::table('pendaftaran_mbkms')->where('id', $rkmRow->pendaftaran_mbkm_id)->value('periode_akademik_id')
                    : null);
        }

        if ($instance instanceof \App\Models\RkpDokumen) {
            $rkmRow = $instance->rkm_id
                ? DB::table('rkms')->where('id', $instance->rkm_id)->first(['periode_akademik_id', 'pendaftaran_mbkm_id'])
                : null;

            return $rkmRow?->periode_akademik_id
                ?? ($rkmRow?->pendaftaran_mbkm_id
                    ? DB::table('pendaftaran_mbkms')->where('id', $rkmRow->pendaftaran_mbkm_id)->value('periode_akademik_id')
                    : null);
        }

        if ($instance instanceof BimbinganMagang
            || $instance instanceof \App\Models\PengajuanSemhas
            || $instance instanceof \App\Models\PenilaianSemhas
        ) {
            return $instance->pendaftaran_mbkm_id
                ? DB::table('pendaftaran_mbkms')->where('id', $instance->pendaftaran_mbkm_id)->value('periode_akademik_id')
                : null;
        }

        if ($instance instanceof \App\Models\PenilaianSemhasMataKuliah) {
            return $instance->penilaianSemhas?->periode_akademik_id
                ?? ($instance->penilaianSemhas?->pendaftaran_mbkm_id
                    ? DB::table('pendaftaran_mbkms')->where('id', $instance->penilaianSemhas->pendaftaran_mbkm_id)->value('periode_akademik_id')
                    : null);
        }

        if ($instance instanceof \App\Models\MonevMitra || $instance instanceof \App\Models\PlottingPemonevMitra) {
            return $instance->periode_akademik_id;
        }

        return null;
    }

    private function forbidden(string $message = 'Data berasal dari Tahun Ajaran Arsip dan hanya dapat dilihat (Read-Only).'): Response
    {
        return response()->json([
            'success' => false,
            'error_code' => 'ERR_ARCHIVE_READ_ONLY',
            'message' => $message,
        ], Response::HTTP_FORBIDDEN);
    }
}
