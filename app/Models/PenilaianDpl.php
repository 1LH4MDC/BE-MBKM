<?php

namespace App\Models;

use App\Traits\FilterableByPeriode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PenilaianDpl extends Model
{
    use FilterableByPeriode;

    protected $table = 'penilaian_dpls';

    protected $fillable = [
        'pendaftaran_mbkm_id',
        'periode_akademik_id',
        'dpl_id',
    ];

    protected $appends = ['jumlah_bimbingan_saat_dinilai', 'rata_rata_nilai'];

    public function getJumlahBimbinganSaatDinilaiAttribute(): int
    {
        $pendaftaran = $this->pendaftaranMbkm;
        if (! $pendaftaran) {
            return 0;
        }

        if (isset($pendaftaran->bimbingans_count)) {
            return (int) $pendaftaran->bimbingans_count;
        }

        if ($pendaftaran->relationLoaded('bimbingans')) {
            return $pendaftaran->bimbingans->count();
        }

        return (int) $pendaftaran->bimbingans()->count();
    }

    public function getRataRataNilaiAttribute(): ?float
    {
        $items = $this->mataKuliahs;
        if ($items->isEmpty()) {
            return null;
        }

        return round((float) $items->avg('nilai'), 2);
    }

    public function pendaftaranMbkm(): BelongsTo
    {
        return $this->belongsTo(PendaftaranMbkm::class, 'pendaftaran_mbkm_id');
    }

    public function periodeAkademik(): BelongsTo
    {
        return $this->belongsTo(PeriodeAkademik::class, 'periode_akademik_id');
    }

    public function dpl(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dpl_id');
    }

    public function mataKuliahs(): HasMany
    {
        return $this->hasMany(PenilaianDplMataKuliah::class, 'penilaian_dpl_id');
    }
}
