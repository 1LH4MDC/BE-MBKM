<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('kuisioner_sesis')) {
            Schema::create('kuisioner_sesis', function (Blueprint $table) {
                $table->id();
                $table->foreignId('periode_akademik_id')->unique()->constrained('periode_akademiks')->cascadeOnDelete();
                $table->string('status', 50)->default('draft');
                $table->dateTime('published_at')->nullable();
                $table->dateTime('closed_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('kuisioner_sesis');
    }
};

