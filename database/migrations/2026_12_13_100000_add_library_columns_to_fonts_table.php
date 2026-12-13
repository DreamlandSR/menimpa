<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * T-19: data tambahan dari fonts/manifest.json untuk FontFace di browser (gaya miring, rentang sumbu font
     * variabel), versi berkas (sha256 → URL berversi, cache panjang), dan info lisensi di pemilih font.
     */
    public function up(): void
    {
        Schema::table('fonts', function (Blueprint $table) {
            $table->boolean('italic')->default(false)->after('weight');
            $table->json('axes')->nullable()->after('italic');
            $table->boolean('latin_ext')->default(true)->after('axes');
            $table->char('sha256', 64)->default('')->after('file');
            $table->string('version', 60)->nullable()->after('license');
            $table->string('designer', 255)->nullable()->after('version');
        });
    }

    public function down(): void
    {
        Schema::table('fonts', function (Blueprint $table) {
            $table->dropColumn(['italic', 'axes', 'latin_ext', 'sha256', 'version', 'designer']);
        });
    }
};
