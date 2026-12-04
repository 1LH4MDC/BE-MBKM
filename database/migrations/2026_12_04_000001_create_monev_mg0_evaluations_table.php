<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('monev_mg0_evaluations')) {
            Schema::create('monev_mg0_evaluations', function (Blueprint $table) {
                $table->uuid('id')->primary();

                $table->foreignId('mitra_id')
                    ->constrained('mitras')
                    ->cascadeOnDelete();
                $table->foreignId('mahasiswa_id')
                    ->constrained('mahasiswas')
                    ->cascadeOnDelete();
                $table->foreignId('pendaftaran_mbkm_id')
                    ->nullable()
                    ->constrained('pendaftaran_mbkms')
                    ->nullOnDelete();
                $table->foreignId('monev_mitra_id')
                    ->nullable()
                    ->constrained('monev_mitras')
                    ->nullOnDelete();
                $table->foreignId('pemonev_id')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();
                $table->foreignId('periode_akademik_id')
                    ->constrained('periode_akademiks')
                    ->cascadeOnDelete();

                $table->json('scores');
                $table->json('aspek_scores')->nullable();
                $table->decimal('nilai_akhir', 4, 2)->nullable();
                $table->string('kategori', 50)->nullable();
                $table->boolean('is_complete')->default(false);
                $table->text('temuan_kendala')->nullable();
                $table->text('rekomendasi_tindak_lanjut')->nullable();
                $table->timestamps();

                $table->unique(
                    ['mitra_id', 'mahasiswa_id', 'periode_akademik_id'],
                    'uniq_monev_mg0_mitra_mhs_periode'
                );
                $table->index(
                    ['mitra_id', 'periode_akademik_id'],
                    'idx_monev_mg0_mitra_periode'
                );
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('monev_mg0_evaluations');
    }
};
