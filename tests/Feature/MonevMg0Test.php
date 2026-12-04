<?php

namespace Tests\Feature;

use App\Models\Mahasiswa;
use App\Models\Mitra;
use App\Models\MonevMg0Evaluation;
use App\Models\PendaftaranMbkm;
use App\Models\PeriodeAkademik;
use App\Models\PlottingPemonevMitra;
use App\Models\ProgramStudi;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MonevMg0Test extends TestCase
{
    private PeriodeAkademik $activePeriode;

    private PeriodeAkademik $archivedPeriode;

    private Mitra $mitra;

    private User $pemonev;

    private User $unassignedDpl;

    private User $ketuaMbkm;

    private User $mahasiswaUser1;

    private Mahasiswa $mahasiswa1;

    private PendaftaranMbkm $pendaftaran1;

    private User $mahasiswaUser2;

    private Mahasiswa $mahasiswa2;

    private PendaftaranMbkm $pendaftaran2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createMinimalSchema();
        $this->seedFixtures();
    }

    private function createMinimalSchema(): void
    {
        Schema::disableForeignKeyConstraints();

        foreach ([
            'monev_mg0_evaluations',
            'monev_proses_mahasiswas',
            'monev_hasil_mahasiswas',
            'monev_mitras',
            'plotting_pemonev_mitras',
            'pendaftaran_mbkms',
            'mahasiswas',
            'dosens',
            'mitras',
            'periode_akademiks',
            'program_studis',
            'role_user',
            'roles',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('nama');
            $table->string('email')->unique();
            $table->string('nim_nip')->nullable();
            $table->string('password');
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('display_name')->nullable();
            $table->timestamps();
        });

        Schema::create('role_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('program_studis', function (Blueprint $table) {
            $table->id();
            $table->string('kode')->unique();
            $table->string('nama');
            $table->timestamps();
        });

        Schema::create('periode_akademiks', function (Blueprint $table) {
            $table->id();
            $table->string('tahun_ajaran');
            $table->string('semester');
            $table->boolean('is_aktif')->default(false);
            $table->decimal('target_nilai_monev', 3, 2)->default(4.00);
            $table->timestamps();
        });

        Schema::create('mitras', function (Blueprint $table) {
            $table->id();
            $table->string('nama');
            $table->string('alamat')->nullable();
            $table->string('kontak')->nullable();
            $table->string('email')->nullable();
            $table->timestamps();
        });

        Schema::create('dosens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('nip')->unique();
            $table->foreignId('program_studi_id')->constrained('program_studis')->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('mahasiswas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('nim')->unique();
            $table->foreignId('program_studi_id')->constrained('program_studis')->cascadeOnDelete();
            $table->unsignedSmallInteger('angkatan');
            $table->timestamps();
        });

        Schema::create('pendaftaran_mbkms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('jenis_pendaftaran')->default('mbkm');
            $table->foreignId('program_studi_id')->constrained('program_studis')->cascadeOnDelete();
            $table->foreignId('mitra_id')->nullable()->constrained('mitras')->nullOnDelete();
            $table->string('posisi_magang')->nullable();
            $table->foreignId('periode_akademik_id')->constrained('periode_akademiks')->cascadeOnDelete();
            $table->string('status')->default('Terverifikasi');
            $table->foreignId('pic_verifikator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('dpl_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('plotting_pemonev_mitras', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mitra_id')->constrained('mitras')->cascadeOnDelete();
            $table->foreignId('periode_akademik_id')->constrained('periode_akademiks')->cascadeOnDelete();
            $table->foreignId('dosen_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('monev_mitras', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mitra_id')->constrained('mitras')->cascadeOnDelete();
            $table->foreignId('periode_akademik_id')->constrained('periode_akademiks')->cascadeOnDelete();
            $table->string('periode_monev', 50);
            $table->date('tanggal_pelaksanaan');
            $table->string('metode_pelaksanaan', 50)->nullable();
            $table->text('catatan_evaluasi')->nullable();
            $table->text('kendala_tindak_lanjut')->nullable();
            $table->json('proyeksi_magang_selanjutnya')->nullable();
            $table->string('dokumentasi_path', 500)->nullable();
            $table->string('dokumentasi_name', 255)->nullable();
            $table->foreignId('filled_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('monev_proses_mahasiswas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('monev_mitra_id')->constrained('monev_mitras')->cascadeOnDelete();
            $table->foreignId('pendaftaran_mbkm_id')->constrained('pendaftaran_mbkms')->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('monev_hasil_mahasiswas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('monev_mitra_id')->constrained('monev_mitras')->cascadeOnDelete();
            $table->foreignId('pendaftaran_mbkm_id')->constrained('pendaftaran_mbkms')->cascadeOnDelete();
            $table->timestamps();
        });

        // Jalankan file migration asli monev_mg0_evaluations
        $migration = require database_path('migrations/2026_12_04_000001_create_monev_mg0_evaluations_table.php');
        $migration->up();

        Schema::enableForeignKeyConstraints();
    }

    private function seedFixtures(): void
    {
        $roleDpl = Role::create(['name' => 'DPL', 'display_name' => 'Dosen Pembimbing Lapangan']);
        $roleTim = Role::create(['name' => 'Tim MBKM', 'display_name' => 'Tim MBKM']);
        $roleKetua = Role::create(['name' => 'Ketua Tim MBKM', 'display_name' => 'Ketua Tim MBKM']);
        $roleMhs = Role::create(['name' => 'Mahasiswa', 'display_name' => 'Mahasiswa']);

        $prodi = ProgramStudi::create(['kode' => 'PSTI', 'nama' => 'Teknologi Informasi']);

        $this->archivedPeriode = PeriodeAkademik::create([
            'tahun_ajaran' => '2025/2026',
            'semester' => 'Genap',
            'is_aktif' => false,
        ]);

        $this->activePeriode = PeriodeAkademik::create([
            'tahun_ajaran' => '2026/2027',
            'semester' => 'Ganjil',
            'is_aktif' => true,
        ]);

        $this->mitra = Mitra::create([
            'nama' => 'PT. Telkom Indonesia',
            'alamat' => 'Jakarta Selatan',
            'kontak' => '021-123456',
            'email' => 'hr@telkom.co.id',
        ]);

        $this->pemonev = User::create([
            'nama' => 'Dr. Pemonev Utama',
            'email' => 'pemonev@fasilkom.ac.id',
            'nim_nip' => '198001012005011001',
            'password' => 'password123',
        ]);
        $this->pemonev->roles()->attach([$roleDpl->id, $roleTim->id]);

        $this->unassignedDpl = User::create([
            'nama' => 'Dosen Lain',
            'email' => 'dosenlain@fasilkom.ac.id',
            'nim_nip' => '198201012006011002',
            'password' => 'password123',
        ]);
        $this->unassignedDpl->roles()->attach([$roleDpl->id]);

        $this->ketuaMbkm = User::create([
            'nama' => 'Ketua Tim MBKM',
            'email' => 'ketua@fasilkom.ac.id',
            'nim_nip' => '197801012003011003',
            'password' => 'password123',
        ]);
        $this->ketuaMbkm->roles()->attach([$roleKetua->id]);

        $this->mahasiswaUser1 = User::create([
            'nama' => 'Danang Rizki Ramadhan',
            'email' => '242410102035@mail.unej.ac.id',
            'nim_nip' => '242410102035',
            'password' => 'password123',
        ]);
        $this->mahasiswaUser1->roles()->attach([$roleMhs->id]);
        $this->mahasiswa1 = Mahasiswa::create([
            'user_id' => $this->mahasiswaUser1->id,
            'nim' => '242410102035',
            'program_studi_id' => $prodi->id,
            'angkatan' => 2024,
        ]);

        $this->mahasiswaUser2 = User::create([
            'nama' => 'Salsabila Nurhaliza',
            'email' => '232410102019@mail.unej.ac.id',
            'nim_nip' => '232410102019',
            'password' => 'password123',
        ]);
        $this->mahasiswaUser2->roles()->attach([$roleMhs->id]);
        $this->mahasiswa2 = Mahasiswa::create([
            'user_id' => $this->mahasiswaUser2->id,
            'nim' => '232410102019',
            'program_studi_id' => $prodi->id,
            'angkatan' => 2023,
        ]);

        $this->pendaftaran1 = PendaftaranMbkm::create([
            'user_id' => $this->mahasiswaUser1->id,
            'jenis_pendaftaran' => 'mbkm',
            'program_studi_id' => $prodi->id,
            'mitra_id' => $this->mitra->id,
            'posisi_magang' => 'UI/UX Designer',
            'periode_akademik_id' => $this->activePeriode->id,
            'status' => 'Terverifikasi',
            'pic_verifikator_id' => $this->pemonev->id,
            'dpl_id' => $this->pemonev->id,
        ]);

        $this->pendaftaran2 = PendaftaranMbkm::create([
            'user_id' => $this->mahasiswaUser2->id,
            'jenis_pendaftaran' => 'mbkm',
            'program_studi_id' => $prodi->id,
            'mitra_id' => $this->mitra->id,
            'posisi_magang' => 'Frontend Developer',
            'periode_akademik_id' => $this->activePeriode->id,
            'status' => 'Terverifikasi',
            'pic_verifikator_id' => $this->pemonev->id,
            'dpl_id' => $this->pemonev->id,
        ]);

        PlottingPemonevMitra::create([
            'mitra_id' => $this->mitra->id,
            'periode_akademik_id' => $this->activePeriode->id,
            'dosen_id' => $this->pemonev->id,
            'assigned_by' => $this->ketuaMbkm->id,
        ]);
    }

    /**
     * @return array<string, int>
     */
    private function fullScores(int $value): array
    {
        $scores = [];
        foreach (MonevMg0Evaluation::INDICATOR_CODES as $code) {
            $scores[$code] = $value;
        }

        return $scores;
    }

    public function test_role_and_scope_access_controls_on_get_and_submit(): void
    {
        // Unauthenticated
        $this->getJson("/api/v1/monev-mitra/mg-0/{$this->mitra->id}")
            ->assertStatus(401);

        // Mahasiswa dilarang mengakses
        $this->actingAs($this->mahasiswaUser1, 'sanctum')
            ->getJson("/api/v1/monev-mitra/mg-0/{$this->mitra->id}")
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'ERR_FORBIDDEN_ROLE');

        // DPL yang tidak diplot pada mitra dilarang melihat & submit
        $this->actingAs($this->unassignedDpl, 'sanctum')
            ->getJson("/api/v1/monev-mitra/mg-0/{$this->mitra->id}")
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'ERR_MONEV_FORBIDDEN_SCOPE');

        $this->actingAs($this->unassignedDpl, 'sanctum')
            ->postJson('/api/v1/monev-mitra/mg-0/submit', [
                'mitra_id' => $this->mitra->id,
                'mahasiswa_id' => $this->mahasiswa1->id,
                'scores' => $this->fullScores(5),
            ])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'ERR_NOT_ASSIGNED_PEMONEV');

        // Ketua Tim MBKM dapat melihat (mode read-only karena tidak diplot)
        $this->actingAs($this->ketuaMbkm, 'sanctum')
            ->getJson("/api/v1/monev-mitra/mg-0/{$this->mitra->id}")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.can_edit', false)
            ->assertJsonCount(2, 'data.evaluations');
    }

    public function test_submit_incomplete_then_complete_and_partner_average_only_counts_complete_rows(): void
    {
        // 1. Submit tidak lengkap untuk Mahasiswa 1 (hanya 3 indikator Aspek A)
        $resIncomplete = $this->actingAs($this->pemonev, 'sanctum')
            ->postJson('/api/v1/monev-mitra/mg-0/submit', [
                'mitra_id' => $this->mitra->id,
                'mahasiswa_id' => $this->mahasiswa1->id,
                'scores' => [
                    'A1' => 5,
                    'A2' => 4,
                    'A3' => 3,
                ],
                'temuan_kendala' => 'Belum semua indikator dikonfirmasi.',
                'rekomendasi_tindak_lanjut' => 'Jadwalkan wawancara lanjutan.',
            ]);

        $resIncomplete->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.evaluation.is_complete', false)
            ->assertJsonPath('data.evaluation.nilai_akhir', null)
            ->assertJsonPath('data.evaluation.kategori', 'Belum Lengkap')
            ->assertJsonPath('data.evaluation.aspek_scores.A', 4)
            ->assertJsonPath('data.mitra_summary.total_complete', 0)
            ->assertJsonPath('data.mitra_summary.rata_rata_indikator.A1', null);

        // 2. Submit lengkap 18 indikator (semua nilai 5) untuk Mahasiswa 2
        $resCompleteMhs2 = $this->actingAs($this->pemonev, 'sanctum')
            ->postJson('/api/v1/monev-mitra/mg-0/submit', [
                'mitra_id' => $this->mitra->id,
                'mahasiswa_id' => $this->mahasiswa2->id,
                'scores' => $this->fullScores(5),
                'temuan_kendala' => 'Tidak ada kendala berarti.',
                'rekomendasi_tindak_lanjut' => 'Pertahankan komunikasi rutin.',
            ]);

        $resCompleteMhs2->assertOk()
            ->assertJsonPath('data.evaluation.is_complete', true)
            ->assertJsonPath('data.evaluation.nilai_akhir', 5)
            ->assertJsonPath('data.evaluation.kategori', 'Sangat Baik')
            ->assertJsonPath('data.mitra_summary.total_complete', 1)
            // Hanya mahasiswa 2 yang lengkap -> A1 rata-rata mitra harus 5, bukan (5+5)/2
            ->assertJsonPath('data.mitra_summary.rata_rata_indikator.A1', 5)
            ->assertJsonPath('data.mitra_summary.rata_rata_indikator.A3', 5)
            ->assertJsonPath('data.mitra_summary.nilai_akhir_mitra', 5)
            ->assertJsonPath('data.mitra_summary.kategori_mitra', 'Sangat Baik');

        // 3. Lengkapi Mahasiswa 1 dengan semua nilai 3 -> rata-rata mitra menjadi 4.00 (Baik)
        $resCompleteMhs1 = $this->actingAs($this->pemonev, 'sanctum')
            ->postJson('/api/v1/monev-mitra/mg-0/submit', [
                'mitra_id' => $this->mitra->id,
                'mahasiswa_id' => $this->mahasiswa1->id,
                'scores' => $this->fullScores(3),
            ]);

        $resCompleteMhs1->assertOk()
            ->assertJsonPath('data.evaluation.is_complete', true)
            ->assertJsonPath('data.evaluation.nilai_akhir', 3)
            ->assertJsonPath('data.evaluation.kategori', 'Cukup')
            ->assertJsonPath('data.mitra_summary.total_complete', 2)
            ->assertJsonPath('data.mitra_summary.rata_rata_indikator.A1', 4)
            ->assertJsonPath('data.mitra_summary.nilai_akhir_mitra', 4)
            ->assertJsonPath('data.mitra_summary.kategori_mitra', 'Baik');

        // Pastikan UUID primary key terbentuk dan tersimpan 2 baris unik
        $this->assertSame(2, MonevMg0Evaluation::count());
        $eval = MonevMg0Evaluation::where('mahasiswa_id', $this->mahasiswa1->id)->firstOrFail();
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $eval->id
        );

        // 4. GET endpoint mengembalikan data tersimpan + mitra_summary yang sinkron
        $this->actingAs($this->pemonev, 'sanctum')
            ->getJson("/api/v1/monev-mitra/mg-0/{$this->mitra->id}")
            ->assertOk()
            ->assertJsonPath('data.can_edit', true)
            ->assertJsonPath('data.mitra_summary.total_mahasiswa', 2)
            ->assertJsonPath('data.mitra_summary.total_complete', 2)
            ->assertJsonPath('data.mitra_summary.nilai_akhir_mitra', 4)
            ->assertJsonPath('data.mitra_summary.kategori_mitra', 'Baik');
    }

    public function test_validation_rejects_invalid_scores_unknown_keys_and_archived_period(): void
    {
        // Nilai > 5 ditolak
        $this->actingAs($this->pemonev, 'sanctum')
            ->postJson('/api/v1/monev-mitra/mg-0/submit', [
                'mitra_id' => $this->mitra->id,
                'mahasiswa_id' => $this->mahasiswa1->id,
                'scores' => ['A1' => 6],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ERR_VALIDATION_FAILED');

        // Key indikator ilegal ditolak
        $this->actingAs($this->pemonev, 'sanctum')
            ->postJson('/api/v1/monev-mitra/mg-0/submit', [
                'mitra_id' => $this->mitra->id,
                'mahasiswa_id' => $this->mahasiswa1->id,
                'scores' => ['Z9' => 5],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ERR_VALIDATION_FAILED');

        // Submit ke periode arsip diblokir oleh middleware check.active.periode
        $this->actingAs($this->pemonev, 'sanctum')
            ->postJson('/api/v1/monev-mitra/mg-0/submit', [
                'mitra_id' => $this->mitra->id,
                'mahasiswa_id' => $this->mahasiswa1->id,
                'periode_akademik_id' => $this->archivedPeriode->id,
                'scores' => $this->fullScores(4),
            ])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'ERR_ARCHIVE_READ_ONLY');
    }

    public function test_unified_monev_mitra_minggu_0_submit_and_show_without_catatan_evaluasi(): void
    {
        $payload = [
            'periode_monev' => 'Minggu ke-0',
            'tanggal_pelaksanaan' => '2026-12-04',
            'periode_akademik_id' => $this->activePeriode->id,
            'penilaian_mahasiswas' => json_encode([
                [
                    'pendaftaran_mbkm_id' => $this->pendaftaran1->id,
                    'mahasiswa_id' => $this->mahasiswa1->id,
                    'scores' => $this->fullScores(4),
                    'temuan_kendala' => 'Perlu akses VPN internal.',
                    'rekomendasi_tindak_lanjut' => 'Koordinasi dengan IT mitra.',
                ],
            ]),
        ];

        $this->actingAs($this->pemonev, 'sanctum')
            ->postJson("/api/v1/monev-mitra/{$this->mitra->id}/submit", $payload)
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->actingAs($this->pemonev, 'sanctum')
            ->getJson("/api/v1/monev-mitra/{$this->mitra->id}")
            ->assertOk()
            ->assertJsonPath('data.monevs.minggu_0.is_filled', true)
            ->assertJsonPath('data.monevs.minggu_0.penilaian_mahasiswas.0.scores.A1', 4)
            ->assertJsonPath('data.monevs.minggu_0.penilaian_mahasiswas.0.temuan_kendala', 'Perlu akses VPN internal.')
            ->assertJsonPath('data.monevs.minggu_0.penilaian_mahasiswas.0.rekomendasi_tindak_lanjut', 'Koordinasi dengan IT mitra.')
            ->assertJsonPath('data.monevs.minggu_0.total_mahasiswa_dinilai', 1);
    }
}
