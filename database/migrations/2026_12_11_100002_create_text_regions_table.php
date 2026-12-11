<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Hasil deteksi (fakta tentang gambar asli). Pilihan, teks baru, dan gaya ada di dokumen editor.
        Schema::create('text_regions', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('project_id')->constrained()->cascadeOnDelete();
            $table->string('source', 10);
            $table->string('granularity', 10);
            $table->foreignId('parent_id')->nullable()->constrained('text_regions')->cascadeOnDelete();
            $table->json('polygon');
            $table->text('ocr_text')->nullable();
            $table->decimal('ocr_score', 4, 3)->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->index(['project_id', 'granularity']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('text_regions');
    }
};
