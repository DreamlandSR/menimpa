<?php

use App\Http\Controllers\Api\AssetController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\TermsAcceptController;
use App\Http\Controllers\EditorController;
use App\Http\Controllers\TermsController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
| Semua route di sini memakai grup `web` (sesi + CSRF) dan EnsureTermsAccepted, kecuali yang dikecualikan
| di EnsureTermsAccepted::EXCEPT. Route yang memuat {project} WAJIB memakai `can:<aksi>,project`.
*/

Route::get('/', fn () => Inertia::render('Home', [
    'appVersion' => config('menimpa.version'),
    'upload' => [
        ...__('upload', [
            'mb' => config('menimpa.upload.max_mb'),
            'side' => config('menimpa.upload.max_side_px'),
            'mp' => config('menimpa.upload.max_megapixels'),
        ]),
        'maxBytes' => (int) config('menimpa.upload.max_mb') * 1024 * 1024,
        'mimes' => config('menimpa.upload.mimes'),
    ],
]))->name('home');

Route::get('/ketentuan', [TermsController::class, 'show'])->name('terms.show');

Route::get('/proyek/{project}', [EditorController::class, 'show'])
    ->middleware('can:view,project')
    ->name('projects.editor');

Route::prefix('api/v1')->name('api.')->group(function () {
    Route::post('/terms/accept', TermsAcceptController::class)->name('terms.accept');

    Route::post('/projects', [ProjectController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('projects.store');

    // Akses diperiksa di controller lewat proyek pemilik aset.
    Route::get('/assets/{asset}', [AssetController::class, 'show'])->name('assets.show');
});
