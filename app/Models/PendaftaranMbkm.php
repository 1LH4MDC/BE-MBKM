<?php

namespace App\Models;

use App\Traits\FilterableByPeriode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PendaftaranMbkm extends Model
{
    use FilterableByPeriode;

    protected bool $hasPreloadedLinkWaDpl = false;

    protected ?string $preloadedLinkWaDpl = null;

    protected $with = [
        'user.mahasiswa',
        'mitra',
    ];

    protected $fillable = [
        'user_id',
        'jenis_pendaftaran',
        'tahap_capstone',
        'program_studi_id',
        'mitra_id',
        'posisi_magang',
        'role_pilihan_1',
        'role_pilihan_2',
        'is_custom_role',
        'periode_akademik_id',
        'transkrip_file_name',
        'transkrip_file_path',
        'transkrip_file_size',
        'loa_file_name',
        'loa_file_path',
        'loa_file_size',
        'portofolio_file_name',
        'portofolio_file_path',
        'portofolio_file_size',
        'status',
        'catatan',
        'lampiran_revisi_path',
        'link_wa_grup',
        'link_logbook',
        'kuisioner_submitted_at',
        'verified_by',
        'verified_at',
        'pic_verifikator_id',
        'dpl_id',
        'penguji_semhas_id',
    ];

    protected function casts(): array
    {
        return [
            'is_custom_role' => 'boolean',
            'kuisioner_submitted_at' => 'datetime',
            'verified_at' => 'datetime',
        ];
    }

    protected $appends = [
        'nim',
        'nama_lengkap',
        'mitra_magang_text',
        'tahun_ajaran',
        'link_wa_dpl',
        'is_plotted_pic',
        'is_plotted_dpl_penguji',
        'sudah_isi_kuisioner',
        'role_penempatan',
        'transkrip_url',
        'portofolio_url',
        'lampiran_revisi_url',
        'lampiran_revisi_name',
        'status_pendaftaran',
        'catatan_verifikasi',
    ];

    protected static function booted(): void
    {
        static::saving(function (PendaftaranMbkm $model) {
            if (empty($model->jenis_pendaftaran)) {
                $model->jenis_pendaftaran = 'mbkm';
            }
            if ($model->jenis_pendaftaran !== 'capstone' && empty($model->pic_verifikator_id) && $model->status === 'Terverifikasi') {
                $model->status = 'Menunggu Verifikasi';
            }
        });
    }

    public function setPreloadedLinkWaDpl(?string $link): static
    {
        $this->hasPreloadedLinkWaDpl = true;
        $this->preloadedLinkWaDpl = $link;

        return $this;
    }

    /**
     * Preload link_wa_dpl untuk sekumpulan PendaftaranMbkm dalam 1 query agar tidak terjadi N+1.
     *
     * @param  iterable<int, self|null>  $pendaftarans
     */
    public static function preloadLinkWaDpl(iterable $pendaftarans): void
    {
        $models = [];
        $dplIds = [];

        foreach ($pendaftarans as $p) {
            if (! $p instanceof self) {
                continue;
            }
            $models[] = $p;
            if ($p->dpl_id) {
                $dplIds[(int) $p->dpl_id] = (int) $p->dpl_id;
            }
        }

        if (empty($models)) {
            return;
        }

        if (empty($dplIds)) {
            foreach ($models as $p) {
                $p->setPreloadedLinkWaDpl(null);
            }

            return;
        }

        $links = DplPeriodeLink::whereIn('dpl_id', array_values($dplIds))
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get(['dpl_id', 'periode_akademik_id', 'link_wa']);

        $byDplPeriode = [];
        $latestByDpl = [];

        foreach ($links as $row) {
            $dplId = (int) $row->dpl_id;
            $periodeId = (int) $row->periode_akademik_id;
            $pairKey = "{$dplId}:{$periodeId}";

            if (! array_key_exists($pairKey, $byDplPeriode)) {
                $byDplPeriode[$pairKey] = $row->link_wa;
            }
            if (! array_key_exists($dplId, $latestByDpl)) {
                $latestByDpl[$dplId] = $row->link_wa;
            }
        }

        foreach ($models as $p) {
            if (! $p->dpl_id) {
                $p->setPreloadedLinkWaDpl(null);

                continue;
            }

            $dplId = (int) $p->dpl_id;
            $resolved = null;

            if ($p->periode_akademik_id) {
                $pairKey = "{$dplId}:".((int) $p->periode_akademik_id);
                if (! empty($byDplPeriode[$pairKey])) {
                    $resolved = $byDplPeriode[$pairKey];
                }
            }

            if (! $resolved) {
                $resolved = $latestByDpl[$dplId] ?? null;
            }

            $p->setPreloadedLinkWaDpl($resolved);
        }
    }

    public function isCapstone(): bool
    {
        return $this->jenis_pendaftaran === 'capstone';
    }

    public function scopeMbkm($query)
    {
        return $query->where(function ($q) {
            $q->where('jenis_pendaftaran', 'mbkm')
                ->orWhereNull('jenis_pendaftaran');
        });
    }

    public function scopeCapstone($query)
    {
        return $query->where('jenis_pendaftaran', 'capstone');
    }

    public function toArray(): array
    {
        $array = parent::toArray();

        if ($this->isCapstone() && empty($array['role_pilihan_1'])) {
            $array['role_pilihan_1'] = $this->attributes['posisi_magang'] ?? null;
        }

        return $array;
    }

    public function getRolePilihan1Attribute($value = null): ?string
    {
        if (! empty($value)) {
            return $value;
        }

        if ($this->isCapstone()) {
            return $this->attributes['posisi_magang'] ?? null;
        }

        return null;
    }

    public function getRolePenempatanAttribute(): ?string
    {
        if (! $this->isCapstone()) {
            return null;
        }

        if ($this->relationLoaded('ujianTulis')) {
            $fromUjian = $this->ujianTulis?->getRawOriginal('role_penempatan');
            if (! empty($fromUjian)) {
                return $fromUjian;
            }
        }

        if ($this->tahap_capstone === 'diterima' || $this->status === 'Terverifikasi') {
            return $this->attributes['posisi_magang'] ?? null;
        }

        return null;
    }

    public function getTranskripUrlAttribute(): ?string
    {
        if (empty($this->transkrip_file_path) && empty($this->transkrip_file_name)) {
            return null;
        }

        return $this->id ? url("/api/v1/pendaftaran-mbkm/{$this->id}/file/transkrip") : null;
    }

    public function getPortofolioUrlAttribute(): ?string
    {
        if (empty($this->portofolio_file_path) && empty($this->portofolio_file_name)) {
            return null;
        }

        return $this->id ? url("/api/v1/pendaftaran-mbkm/{$this->id}/file/portofolio") : null;
    }

    public function getNimAttribute($value = null): ?string
    {
        if (! empty($value)) {
            return $value;
        }

        return $this->user?->mahasiswa?->nim ?? $this->user?->nim_nip;
    }

    public function getNamaLengkapAttribute($value = null): ?string
    {
        if (! empty($value)) {
            return $value;
        }

        return $this->user?->nama;
    }

    public function getMitraMagangTextAttribute($value = null): ?string
    {
        if (! empty($value)) {
            return $value;
        }

        return $this->mitra?->nama;
    }

    public function getSudahIsiKuisionerAttribute($value = null): bool
    {
        if ($value !== null) {
            return (bool) $value;
        }

        return ! empty($this->kuisioner_submitted_at);
    }

    public function getIsPlottedPicAttribute($value = null): bool
    {
        return ! empty($this->pic_verifikator_id);
    }

    public function getIsPlottedDplPengujiAttribute($value = null): bool
    {
        return ! empty($this->dpl_id) && ! empty($this->penguji_semhas_id);
    }

    public function getLinkWaDplAttribute($value = null): ?string
    {
        if (! empty($value)) {
            return $value;
        }

        if ($this->hasPreloadedLinkWaDpl) {
            return $this->preloadedLinkWaDpl;
        }

        if (! $this->dpl_id) {
            return null;
        }

        if ($this->periode_akademik_id) {
            $link = DplPeriodeLink::where('dpl_id', $this->dpl_id)
                ->where('periode_akademik_id', $this->periode_akademik_id)
                ->value('link_wa');
            if ($link) {
                return $link;
            }
        }

        return DplPeriodeLink::where('dpl_id', $this->dpl_id)->latest('updated_at')->value('link_wa');
    }

    public function getTahunAjaranAttribute($value = null): ?string
    {
        if (! empty($value)) {
            return $value;
        }

        return $this->periodeAkademik?->nama_lengkap;
    }

    public function getLampiranRevisiUrlAttribute(): ?string
    {
        if (empty($this->lampiran_revisi_path)) {
            return null;
        }

        if (Str::startsWith($this->lampiran_revisi_path, ['http://', 'https://', 'data:'])) {
            return $this->lampiran_revisi_path;
        }

        return url(Storage::url($this->lampiran_revisi_path));
    }

    public function getLampiranRevisiNameAttribute(): ?string
    {
        if (empty($this->lampiran_revisi_path)) {
            return null;
        }

        return basename($this->lampiran_revisi_path);
    }

    public function getStatusPendaftaranAttribute(): ?string
    {
        return $this->status;
    }

    public function getCatatanVerifikasiAttribute(): ?string
    {
        return $this->catatan;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function programStudi(): BelongsTo
    {
        return $this->belongsTo(ProgramStudi::class);
    }

    public function mitra(): BelongsTo
    {
        return $this->belongsTo(Mitra::class);
    }

    public function periodeAkademik(): BelongsTo
    {
        return $this->belongsTo(PeriodeAkademik::class);
    }

    public function verifikator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function picVerifikator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pic_verifikator_id');
    }

    public function dpl(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dpl_id');
    }

    public function pengujiSemhas(): BelongsTo
    {
        return $this->belongsTo(User::class, 'penguji_semhas_id');
    }

    public function rkm(): HasOne
    {
        return $this->hasOne(Rkm::class);
    }

    public function suratPengantarMahasiswas(): HasMany
    {
        return $this->hasMany(SuratPengantarMahasiswa::class);
    }

    public function bimbingans(): HasMany
    {
        return $this->hasMany(BimbinganMagang::class)->orderBy('bimbingan_ke');
    }

    public function pengajuanSemhas(): HasOne
    {
        return $this->hasOne(PengajuanSemhas::class, 'pendaftaran_mbkm_id');
    }

    public function penilaianSemhas(): HasOne
    {
        return $this->hasOne(PenilaianSemhas::class, 'pendaftaran_mbkm_id');
    }

    public function penilaianSupervisor(): HasOne
    {
        return $this->hasOne(PenilaianSupervisor::class, 'pendaftaran_mbkm_id');
    }

    public function penilaianDpl(): HasOne
    {
        return $this->hasOne(PenilaianDpl::class, 'pendaftaran_mbkm_id');
    }

    public function pilihanMitras(): HasMany
    {
        return $this->hasMany(PendaftaranCapstonePilihanMitra::class, 'pendaftaran_mbkm_id')->orderBy('urutan');
    }

    public function ujianTulis(): HasOne
    {
        return $this->hasOne(CapstoneUjianTulis::class, 'pendaftaran_mbkm_id')->chaperone();
    }
}
