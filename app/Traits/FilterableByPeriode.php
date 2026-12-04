<?php

namespace App\Traits;

use App\Support\MasterDataCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

trait FilterableByPeriode
{
    public function scopeFilterTahunAjaran(Builder $query, Request $request): Builder
    {
        $id = $request->input('periode_akademik_id') ?? $request->input('periode_id') ?? $request->query('periode_akademik_id') ?? $request->query('periode_id');
        if (! empty($id) && is_numeric($id)) {
            $table = $this->getTable();

            return $query->where("{$table}.periode_akademik_id", (int) $id);
        }

        $rawTahun = $request->input('tahun_ajaran') ?? $request->query('tahun_ajaran');
        if (! $rawTahun || in_array(strtolower(trim((string) $rawTahun)), ['semua', 'semua tahun ajaran', 'all'], true)) {
            return $query;
        }

        $trimmed = trim((string) $rawTahun);
        $periodeIds = MasterDataCache::resolvePeriodeIdsFromLabel($trimmed);

        if (empty($periodeIds)) {
            return $query->whereRaw('1 = 0');
        }

        $table = $this->getTable();
        $hasPeriode = method_exists($this, 'periodeAkademik');
        $hasPendaftaran = method_exists($this, 'pendaftaranMbkm');

        if ($hasPeriode && ! $hasPendaftaran) {
            return count($periodeIds) === 1
                ? $query->where("{$table}.periode_akademik_id", $periodeIds[0])
                : $query->whereIn("{$table}.periode_akademik_id", $periodeIds);
        }

        if (! $hasPeriode && $hasPendaftaran) {
            return $query->whereHas('pendaftaranMbkm', function (Builder $pq) use ($periodeIds) {
                if (count($periodeIds) === 1) {
                    $pq->where('periode_akademik_id', $periodeIds[0]);
                } else {
                    $pq->whereIn('periode_akademik_id', $periodeIds);
                }
            });
        }

        if ($hasPeriode && $hasPendaftaran) {
            return $query->where(function (Builder $subQ) use ($table, $periodeIds) {
                if (count($periodeIds) === 1) {
                    $subQ->where("{$table}.periode_akademik_id", $periodeIds[0])
                        ->orWhereHas('pendaftaranMbkm', fn (Builder $pq) => $pq->where('periode_akademik_id', $periodeIds[0]));
                } else {
                    $subQ->whereIn("{$table}.periode_akademik_id", $periodeIds)
                        ->orWhereHas('pendaftaranMbkm', fn (Builder $pq) => $pq->whereIn('periode_akademik_id', $periodeIds));
                }
            });
        }

        return $query;
    }
}
