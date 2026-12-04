<?php

namespace App\Traits;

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

        $parts = preg_split('/\s+/', $trimmed);
        $tahun = $parts[0] ?? null;
        $semester = $parts[1] ?? null;

        return $query->where(function (Builder $subQ) use ($tahun, $semester) {
            if (method_exists($this, 'periodeAkademik')) {
                $subQ->orWhereHas('periodeAkademik', function ($q) use ($tahun, $semester) {
                    if ($tahun && $semester) {
                        $q->where('tahun_ajaran', $tahun)->where('semester', $semester);
                    } elseif ($tahun) {
                        $q->where('tahun_ajaran', $tahun);
                    }
                });
            }

            if (method_exists($this, 'pendaftaranMbkm')) {
                $subQ->orWhereHas('pendaftaranMbkm', function ($pq) use ($tahun, $semester) {
                    $pq->whereHas('periodeAkademik', function ($q) use ($tahun, $semester) {
                        if ($tahun && $semester) {
                            $q->where('tahun_ajaran', $tahun)->where('semester', $semester);
                        } elseif ($tahun) {
                            $q->where('tahun_ajaran', $tahun);
                        }
                    });
                });
            }
        });
    }
}
