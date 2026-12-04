<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bimbingan_magangs')) {
            Schema::table('bimbingan_magangs', function (Blueprint $table) {
                if (! Schema::hasColumn('bimbingan_magangs', 'foto_uploaded_by_role')) {
                    $table->string('foto_uploaded_by_role', 50)->nullable()->after('foto_bukti_path');
                }
            });
        }

        if (Schema::hasTable('pendaftaran_mbkms')) {
            Schema::table('pendaftaran_mbkms', function (Blueprint $table) {
                if (! Schema::hasColumn('pendaftaran_mbkms', 'sudah_isi_kuisioner')) {
                    $table->boolean('sudah_isi_kuisioner')->default(false)->after('link_wa_dpl');
                }
                if (! Schema::hasColumn('pendaftaran_mbkms', 'kuisioner_submitted_at')) {
                    $table->dateTime('kuisioner_submitted_at')->nullable()->after('sudah_isi_kuisioner');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('pendaftaran_mbkms')) {
            Schema::table('pendaftaran_mbkms', function (Blueprint $table) {
                $cols = array_filter(
                    ['sudah_isi_kuisioner', 'kuisioner_submitted_at'],
                    fn ($c) => Schema::hasColumn('pendaftaran_mbkms', $c)
                );
                if (! empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('bimbingan_magangs')) {
            Schema::table('bimbingan_magangs', function (Blueprint $table) {
                if (Schema::hasColumn('bimbingan_magangs', 'foto_uploaded_by_role')) {
                    $table->dropColumn('foto_uploaded_by_role');
                }
            });
        }
    }
};

