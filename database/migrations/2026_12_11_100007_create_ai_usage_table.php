<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Hanya angka pemakaian; tidak pernah menyimpan isi prompt atau gambar.
        Schema::create('ai_usage', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('project_id')->nullable()->constrained()->nullOnDelete();
            $table->string('feature', 20);
            $table->string('model', 120);
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->string('status', 20);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['feature', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usage');
    }
};
