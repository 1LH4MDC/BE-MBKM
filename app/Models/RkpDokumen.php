<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RkpDokumen extends Model
{
    protected $fillable = [
        'rkm_id',
        'pendaftaran_mbkm_id',
        'nomor_dokumen',
        'judul',
        'durasi_pelaksanaan',
        'semester_tahun_akademik',
        'prasyarat_sks',
        'nama_dpl',
        'nip_dpl',
        'nama_kaprodi',
        'nip_kaprodi',
        'status',
        'disahkan_oleh',
        'disahkan_at',
        'file_pdf_path',
    ];

    protected $appends = [
        'snapshot_data',
    ];

    protected function casts(): array
    {
        return [
            'disahkan_at' => 'datetime',
        ];
    }

    public function getSnapshotDataAttribute($value = null): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            return json_decode($value, true) ?: [];
        }

        $p = $this->pendaftaranMbkm;
        $rkm = $this->rkm;

        return [
            'periode' => $p?->tahun_ajaran,
            'profil' => [
                'nim' => $p?->nim,
                'nama' => $p?->nama_lengkap,
                'program_studi' => $p?->programStudi?->nama,
            ],
            'mitra' => [
                'nama' => $p?->mitra_magang_text,
                'alamat' => $p?->mitra?->alamat,
                'posisi' => $p?->posisi_magang,
            ],
            'total_sks' => $rkm?->total_sks ?? 0,
        ];
    }

    public function rkm(): BelongsTo
    {
        return $this->belongsTo(Rkm::class);
    }

    public function pendaftaranMbkm(): BelongsTo
    {
        return $this->belongsTo(PendaftaranMbkm::class);
    }

    public function pengesah(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disahkan_oleh');
    }
}
