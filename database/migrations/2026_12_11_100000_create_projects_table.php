<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // Disiapkan untuk akun kelak; selalu null di MVP (lihat ProjectPolicy).
            $table->unsignedBigInteger('owner_id')->nullable()->index();
            $table->string('title', 120)->nullable();
            $table->string('status', 20)->default('active');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            // Tanpa FK: assets merujuk balik ke projects (cascade), FK dua arah membuat hapus berantai
            // MySQL gagal. Keutuhan dijaga ProjectStorage (asset harus milik proyek yang sama).
            $table->char('original_asset_id', 26)->nullable();
            $table->unsignedInteger('current_revision')->default(0);
            $table->timestamp('saved_at')->nullable();
            $table->timestamp('last_activity_at')->useCurrent();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['saved_at', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('projects');
    }
};
