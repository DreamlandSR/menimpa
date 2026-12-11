<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('project_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('seq');
            $table->json('document');
            $table->string('action', 60);
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['project_id', 'seq']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_revisions');
    }
};
