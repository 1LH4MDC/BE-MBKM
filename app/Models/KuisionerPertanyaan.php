<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KuisionerPertanyaan extends Model
{
    protected $fillable = [
        'tahun_ajaran_id',
        'kategori_id',
        'nomor_urut',
        'pertanyaan',
        'tipe_input',
        'opsi_pilihan',
        'is_active',
    ];

    protected $appends = [
        'tahun_ajaran',
        'kategori',
    ];

    protected $casts = [
        'nomor_urut' => 'integer',
        'opsi_pilihan' => 'array',
        'is_active' => 'boolean',
    ];

    public function getTahunAjaranAttribute($value = null): ?string
    {
        if (! empty($value)) {
            return $value;
        }

        return $this->periodeAkademik?->nama_lengkap;
    }

    public function getKategoriAttribute($value = null): ?string
    {
        if (! empty($value)) {
            return $value;
        }

        return $this->kategoriKategori?->slug;
    }

    public function kategoriKategori(): BelongsTo
    {
        return $this->belongsTo(KuisionerKategori::class, 'kategori_id');
    }

    public function periodeAkademik(): BelongsTo
    {
        return $this->belongsTo(PeriodeAkademik::class, 'tahun_ajaran_id');
    }
}
