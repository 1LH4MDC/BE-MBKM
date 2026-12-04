<?php

namespace App\Models;

use App\Traits\FilterableByPeriode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Rkm extends Model
{
    use FilterableByPeriode;

    protected $fillable = [
        'pendaftaran_mbkm_id',
        'periode_akademik_id',
        'user_id',
        'paket_konversi_id',
        'status',
        'catatan_pic',
        'reviewed_by',
        'approved_at',
    ];

    protected $appends = [
        'tahun_ajaran',
        'total_sks',
    ];

    protected function casts(): array
    {
        return [
            'approved_at' => 'datetime',
        ];
    }

    public function getTotalSksAttribute($value = null): int
    {
        if ($value !== null) {
            return (int) $value;
        }

        $items = $this->relationLoaded('items') ? $this->items : $this->items()->with('mataKuliah')->get();

        return (int) $items->filter(fn ($i) => $i->status_mk !== 'dropped')->sum(fn ($i) => (int) $i->sks);
    }

    public function getTahunAjaranAttribute($value = null): ?string
    {
        if (! empty($value)) {
            return $value;
        }

        return $this->periodeAkademik?->nama_lengkap ?? $this->pendaftaranMbkm?->tahun_ajaran;
    }

    public function pendaftaranMbkm(): BelongsTo
    {
        return $this->belongsTo(PendaftaranMbkm::class);
    }

    public function periodeAkademik(): BelongsTo
    {
        return $this->belongsTo(PeriodeAkademik::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function paketKonversi(): BelongsTo
    {
        return $this->belongsTo(PaketKonversi::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(RkmMataKuliah::class, 'rkm_id');
    }

    public function rkpDokumen(): HasOne
    {
        return $this->hasOne(RkpDokumen::class);
    }
}

