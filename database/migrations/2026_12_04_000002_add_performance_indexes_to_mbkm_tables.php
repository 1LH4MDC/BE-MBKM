<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Daftar index performa PostgreSQL (semua nama eksplisit <= 27 karakter, bebas bentrok).
     * Format: [table => [index_name => [columns...]]]
     *
     * @var array<string, array<string, array<int, string>>>
     */
    private const INDEX_MAP = [
        'pendaftaran_mbkms' => [
            'idx_pm_periode_jenis_status' => ['periode_akademik_id', 'jenis_pendaftaran', 'status'],
            'idx_pm_mitra_periode_status' => ['mitra_id', 'periode_akademik_id', 'status'],
            'idx_pm_pic_periode' => ['pic_verifikator_id', 'periode_akademik_id'],
            'idx_pm_dpl_periode' => ['dpl_id', 'periode_akademik_id'],
            'idx_pm_penguji_periode' => ['penguji_semhas_id', 'periode_akademik_id'],
            'idx_pm_prodi_id' => ['program_studi_id'],
        ],
        'rkms' => [
            'idx_rkms_periode_status' => ['periode_akademik_id', 'status'],
            'idx_rkms_paket_id' => ['paket_konversi_id'],
            'idx_rkms_updated_at' => ['updated_at'],
        ],
        'rkm_mata_kuliahs' => [
            'idx_rkm_mk_rkm_status' => ['rkm_id', 'status_mk'],
            'idx_rkm_mk_mk_id' => ['mata_kuliah_id'],
        ],
        'rkm_jobdesks' => [
            'idx_rkm_jd_rkm_mk_urutan' => ['rkm_mata_kuliah_id', 'urutan'],
        ],
        'bimbingan_magangs' => [
            'idx_bimb_dpl_periode' => ['dpl_id', 'periode_akademik_id'],
            'idx_bimb_periode_id' => ['periode_akademik_id'],
        ],
        'bimbingan_mata_kuliah_statuses' => [
            'idx_bimb_mk_bimb_mk' => ['bimbingan_magang_id', 'mata_kuliah_id'],
            'idx_bimb_mk_mk_id' => ['mata_kuliah_id'],
        ],
        'monev_mitras' => [
            'idx_mm_periode_tahap' => ['periode_akademik_id', 'periode_monev'],
            'idx_mm_filled_by' => ['filled_by_id'],
        ],
        'plotting_pemonev_mitras' => [
            'idx_ppm_dosen_periode' => ['dosen_id', 'periode_akademik_id'],
            'idx_ppm_periode_mitra' => ['periode_akademik_id', 'mitra_id'],
        ],
        'monev_proses_mahasiswas' => [
            'idx_mpm_pendaftaran_id' => ['pendaftaran_mbkm_id'],
        ],
        'monev_hasil_mahasiswas' => [
            'idx_mhm_pendaftaran_id' => ['pendaftaran_mbkm_id'],
        ],
        'monev_mg0_evaluations' => [
            'idx_mg0_pendaftaran_id' => ['pendaftaran_mbkm_id'],
            'idx_mg0_monev_mitra_id' => ['monev_mitra_id'],
        ],
        'kuisioner_jawabans' => [
            'idx_kj_ta_mhs' => ['tahun_ajaran_id', 'mahasiswa_user_id'],
            'idx_kj_ta_dpl' => ['tahun_ajaran_id', 'dpl_user_id'],
            'idx_kj_ta_mitra' => ['tahun_ajaran_id', 'mitra_id'],
            'idx_kj_pendaftaran_id' => ['pendaftaran_mbkm_id'],
        ],
        'kuisioner_kategoris' => [
            'idx_kk_ta_active_urutan' => ['tahun_ajaran_id', 'is_active', 'urutan'],
            'idx_kk_ta_slug' => ['tahun_ajaran_id', 'slug'],
        ],
        'kuisioner_pertanyaans' => [
            'idx_kp_ta_kat_active' => ['tahun_ajaran_id', 'kategori_id', 'is_active', 'nomor_urut'],
            'idx_kp_kat_urutan' => ['kategori_id', 'nomor_urut'],
        ],
        'kuisioner_jawaban_details' => [
            'idx_kjd_pertanyaan_id' => ['kuisioner_pertanyaan_id'],
        ],
        'surat_pengantars' => [
            'idx_sp_periode_status' => ['periode_akademik_id', 'status'],
            'idx_sp_user_periode' => ['user_id', 'periode_akademik_id'],
        ],
        'surat_pengantar_mahasiswas' => [
            'idx_spm_user_id' => ['user_id'],
            'idx_spm_pendaftaran_id' => ['pendaftaran_mbkm_id'],
        ],
        'pengajuan_semhas' => [
            'idx_psh_periode_status' => ['periode_akademik_id', 'status_kelayakan'],
        ],
        'penilaian_semhas' => [
            'idx_psem_periode_penguji' => ['periode_akademik_id', 'penguji_id'],
            'idx_psem_pengajuan_id' => ['pengajuan_semhas_id'],
        ],
        'penilaian_supervisors' => [
            'idx_pspv_periode_pic' => ['periode_akademik_id', 'pic_id'],
        ],
        'penilaian_dpls' => [
            'idx_pdpl_periode_dpl' => ['periode_akademik_id', 'dpl_id'],
        ],
        'penilaian_semhas_mata_kuliahs' => [
            'idx_psem_mk_parent_mk' => ['penilaian_semhas_id', 'mata_kuliah_id'],
            'idx_psem_mk_mk_id' => ['mata_kuliah_id'],
        ],
        'penilaian_supervisor_mata_kuliahs' => [
            'idx_pspv_mk_parent_mk' => ['penilaian_supervisor_id', 'mata_kuliah_id'],
            'idx_pspv_mk_mk_id' => ['mata_kuliah_id'],
        ],
        'penilaian_dpl_mata_kuliahs' => [
            'idx_pdpl_mk_parent_mk' => ['penilaian_dpl_id', 'mata_kuliah_id'],
            'idx_pdpl_mk_mk_id' => ['mata_kuliah_id'],
        ],
        'mata_kuliahs' => [
            'idx_mk_prodi_lingkup' => ['program_studi_id', 'lingkup'],
        ],
        'cpls' => [
            'idx_cpls_prodi_id' => ['program_studi_id'],
        ],
        'cpmks' => [
            'idx_cpmks_cpl_id' => ['cpl_id'],
        ],
        'mk_jobdesks' => [
            'idx_mk_jd_mk_urutan' => ['mata_kuliah_id', 'urutan'],
        ],
        'paket_konversis' => [
            'idx_pk_prodi_id' => ['program_studi_id'],
        ],
        'rkp_dokumens' => [
            'idx_rkp_pendaftaran_id' => ['pendaftaran_mbkm_id'],
        ],
        'periode_akademiks' => [
            'idx_pa_is_aktif' => ['is_aktif'],
        ],
    ];

    public function up(): void
    {
        foreach (self::INDEX_MAP as $tableName => $indexes) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName, $indexes) {
                foreach ($indexes as $indexName => $columns) {
                    if (
                        Schema::hasColumns($tableName, $columns)
                        && ! Schema::hasIndex($tableName, $indexName)
                    ) {
                        $table->index($columns, $indexName);
                    }
                }
            });
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::INDEX_MAP, true) as $tableName => $indexes) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName, $indexes) {
                foreach (array_reverse(array_keys($indexes)) as $indexName) {
                    if (Schema::hasIndex($tableName, $indexName)) {
                        $table->dropIndex($indexName);
                    }
                }
            });
        }
    }
};
