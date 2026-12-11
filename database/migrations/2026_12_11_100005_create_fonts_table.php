<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Diisi dari fonts/manifest.json oleh menimpa:fonts-sync (T-19).
        Schema::create('fonts', function (Blueprint $table) {
            $table->string('id', 80)->primary();
            $table->string('family', 120);
            $table->string('style', 40);
            $table->unsignedSmallInteger('weight');
            $table->string('category', 20);
            $table->string('file', 255);
            $table->string('license', 40);
            $table->string('source_url', 255);
            $table->json('alias_of')->nullable();
            $table->json('features')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();

            $table->index(['enabled', 'category']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fonts');
    }
};
