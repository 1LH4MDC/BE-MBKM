<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pendaftaran_mbkms')) {
            Schema::table('pendaftaran_mbkms', function (Blueprint $table) {
                if (! Schema::hasColumn('pendaftaran_mbkms', 'role_pilihan_1')) {
                    $table->string('role_pilihan_1', 100)->nullable()->after('posisi_magang');
                }
                if (! Schema::hasColumn('pendaftaran_mbkms', 'role_pilihan_2')) {
                    $table->string('role_pilihan_2', 100)->nullable()->after('role_pilihan_1');
                }
            });
        }

        if (Schema::hasTable('capstone_ujian_tulis')) {
            Schema::table('capstone_ujian_tulis', function (Blueprint $table) {
                if (! Schema::hasColumn('capstone_ujian_tulis', 'role_penempatan')) {
                    $table->string('role_penempatan', 100)->nullable()->after('catatan');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('capstone_ujian_tulis') && Schema::hasColumn('capstone_ujian_tulis', 'role_penempatan')) {
            Schema::table('capstone_ujian_tulis', function (Blueprint $table) {
                $table->dropColumn('role_penempatan');
            });
        }

        if (Schema::hasTable('pendaftaran_mbkms')) {
            $columns = array_values(array_filter(
                ['role_pilihan_1', 'role_pilihan_2'],
                fn (string $col) => Schema::hasColumn('pendaftaran_mbkms', $col)
            ));

            if (! empty($columns)) {
                Schema::table('pendaftaran_mbkms', function (Blueprint $table) use ($columns) {
                    $table->dropColumn($columns);
                });
            }
        }
    }
};
