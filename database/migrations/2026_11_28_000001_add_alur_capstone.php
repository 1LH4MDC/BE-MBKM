<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (Schema::hasTable('pendaftaran_mbkms') && Schema::hasColumn('pendaftaran_mbkms', 'nim')) {
            $normPath = __DIR__.'/2026_11_27_000001_normalisasi_tabel.php';
            if (is_file($normPath)) {
                $normMigration = require $normPath;
                if (is_object($normMigration) && method_exists($normMigration, 'up')) {
                    $normMigration->up();
                }
            }
        }

        if (Schema::hasTable('pendaftaran_mbkms')) {
            Schema::table('pendaftaran_mbkms', function (Blueprint $table) {
                if (! Schema::hasColumn('pendaftaran_mbkms', 'jenis_pendaftaran')) {
                    $table->string('jenis_pendaftaran', 20)->default('mbkm')->index()->after('user_id');
                }
                if (! Schema::hasColumn('pendaftaran_mbkms', 'tahap_capstone')) {
                    $table->string('tahap_capstone', 30)->nullable()->index()->after('jenis_pendaftaran');
                }
                if (! Schema::hasColumn('pendaftaran_mbkms', 'portofolio_file_name')) {
                    $table->string('portofolio_file_name')->nullable()->after('loa_file_size');
                }
                if (! Schema::hasColumn('pendaftaran_mbkms', 'portofolio_file_path')) {
                    $table->string('portofolio_file_path')->nullable()->after('portofolio_file_name');
                }
                if (! Schema::hasColumn('pendaftaran_mbkms', 'portofolio_file_size')) {
                    $table->string('portofolio_file_size', 30)->nullable()->after('portofolio_file_path');
                }
            });

            Schema::table('pendaftaran_mbkms', function (Blueprint $table) {
                if (Schema::hasColumn('pendaftaran_mbkms', 'transkrip_file_name')) {
                    $table->string('transkrip_file_name')->nullable()->change();
                }
                if (Schema::hasColumn('pendaftaran_mbkms', 'transkrip_file_path')) {
                    $table->string('transkrip_file_path')->nullable()->change();
                }
                if (Schema::hasColumn('pendaftaran_mbkms', 'transkrip_file_size')) {
                    $table->string('transkrip_file_size', 30)->nullable()->change();
                }
                if (Schema::hasColumn('pendaftaran_mbkms', 'loa_file_name')) {
                    $table->string('loa_file_name')->nullable()->change();
                }
                if (Schema::hasColumn('pendaftaran_mbkms', 'loa_file_path')) {
                    $table->string('loa_file_path')->nullable()->change();
                }
                if (Schema::hasColumn('pendaftaran_mbkms', 'loa_file_size')) {
                    $table->string('loa_file_size', 30)->nullable()->change();
                }
            });

            DB::table('pendaftaran_mbkms')
                ->whereNull('jenis_pendaftaran')
                ->update(['jenis_pendaftaran' => 'mbkm']);
        }

        if (! Schema::hasTable('pendaftaran_capstone_pilihan_mitras')) {
            Schema::create('pendaftaran_capstone_pilihan_mitras', function (Blueprint $table) {
                $table->id();
                $table->foreignId('pendaftaran_mbkm_id')->constrained('pendaftaran_mbkms')->cascadeOnDelete();
                $table->foreignId('mitra_id')->constrained('mitras')->cascadeOnDelete();
                $table->unsignedTinyInteger('urutan');
                $table->timestamps();

                $table->unique(['pendaftaran_mbkm_id', 'urutan'], 'uniq_capstone_pilihan_urutan');
                $table->unique(['pendaftaran_mbkm_id', 'mitra_id'], 'uniq_capstone_pilihan_mitra');
            });
        }

        if (! Schema::hasTable('capstone_ujian_tulis')) {
            Schema::create('capstone_ujian_tulis', function (Blueprint $table) {
                $table->id();
                $table->foreignId('pendaftaran_mbkm_id')->unique()->constrained('pendaftaran_mbkms')->cascadeOnDelete();
                $table->decimal('nilai', 5, 2)->nullable();
                $table->date('tanggal_ujian')->nullable();
                $table->text('catatan')->nullable();
                $table->foreignId('diinput_oleh')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('ditempatkan_oleh')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('ditempatkan_at')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('roles')) {
            $now = now();
            $newRoles = [
                ['name' => 'Ketua Capstone', 'display_name' => 'Ketua Capstone', 'description' => 'Mengelola seleksi portofolio, ujian tulis, penempatan mitra, plotting DPL, dan rekap nilai akhir Capstone.'],
                ['name' => 'Tim Capstone', 'display_name' => 'Tim Capstone', 'description' => 'Melakukan seleksi portofolio, penilaian ujian tulis, penempatan mitra, dan verifikasi RKM Capstone.'],
            ];
            foreach ($newRoles as $r) {
                DB::table('roles')->updateOrInsert(
                    ['name' => $r['name']],
                    [
                        'display_name' => $r['display_name'],
                        'description' => $r['description'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]
                );
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('capstone_ujian_tulis');
        Schema::dropIfExists('pendaftaran_capstone_pilihan_mitras');

        if (Schema::hasTable('pendaftaran_mbkms')) {
            $cols = array_values(array_filter(
                ['jenis_pendaftaran', 'tahap_capstone', 'portofolio_file_name', 'portofolio_file_path', 'portofolio_file_size'],
                fn ($c) => Schema::hasColumn('pendaftaran_mbkms', $c)
            ));
            if (! empty($cols)) {
                Schema::table('pendaftaran_mbkms', function (Blueprint $table) use ($cols) {
                    $table->dropColumn($cols);
                });
            }
        }
    }
};
