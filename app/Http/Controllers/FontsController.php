<?php

namespace App\Http\Controllers;

use App\Enums\FontCategory;
use App\Http\Controllers\Api\FontController;
use App\Models\Font;
use App\Services\Fonts\FontLibrary;
use Inertia\Inertia;
use Inertia\Response;

class FontsController extends Controller
{
    /**
     * Halaman "Pustaka font": cari, saring kategori, pratinjau, dan info lisensi tiap font.
     */
    public function show(FontLibrary $library): Response
    {
        $fonts = FontController::enabled();

        return Inertia::render('Fonts', [
            'fonts' => $fonts->map(fn (Font $font) => $library->payload($font))->values(),
            'aliases' => $fonts->isEmpty() ? [] : $library->aliases($fonts->keys()->all()),
            'categories' => FontCategory::values(),
            'strings' => __('fonts'),
        ]);
    }
}
