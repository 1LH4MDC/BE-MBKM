<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PendaftaranCapstonePilihanMitra extends Model
{
    protected $table = 'pendaftaran_capstone_pilihan_mitras';

    protected $with = ['mitra'];

    protected $fillable = [
        'pendaftaran_mbkm_id',
        'mitra_id',
        'urutan',
    ];

    protected $appends = ['nama_mitra'];

    protected $casts = [
        'urutan' => 'integer',
    ];

    public function pendaftaranMbkm(): BelongsTo
    {
        return $this->belongsTo(PendaftaranMbkm::class, 'pendaftaran_mbkm_id');
    }

    public function mitra(): BelongsTo
    {
        return $this->belongsTo(Mitra::class, 'mitra_id');
    }

    public function getNamaMitraAttribute(): ?string
    {
        return $this->mitra?->nama;
    }
}
