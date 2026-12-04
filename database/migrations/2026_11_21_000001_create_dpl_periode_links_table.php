<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('dpl_periode_links')) {
            Schema::create('dpl_periode_links', function (Blueprint $table) {
                $table->id();
                $table->foreignId('dpl_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('periode_akademik_id')->constrained('periode_akademiks')->cascadeOnDelete();
                $table->string('link_wa', 500)->nullable();
                $table->timestamps();

                $table->unique(['dpl_id', 'periode_akademik_id'], 'unique_dpl_periode');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('dpl_periode_links');
    }
};

