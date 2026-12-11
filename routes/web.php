<?php

use App\Http\Controllers\Api\AssetController;
use App\Http\Controllers\Api\MaintenanceController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\ProjectSaveController;
use App\Http\Controllers\Api\TermsAcceptController;
use App\Http\Controllers\EditorController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\TermsController;
use Illuminate\Support\Facades\Route;

/*
| Semua route di sini memakai grup `web` (sesi + CSRF) dan EnsureTermsAccepted, kecuali yang dikecualikan
| di EnsureTermsAccepted::EXCEPT. Route yang memuat {project} WAJIB memakai `can:<aksi>,project` dan
| `project.activity` (404 bila kedaluwarsa, memperpanjang masa simpan).
*/

Route::get('/', HomeController::class)->name('home');

Route::get('/ketentuan', [TermsController::class, 'show'])->name('terms.show');

Route::get('/pengaturan', [SettingsController::class, 'show'])->name('settings');

Route::get('/proyek/{project}', [EditorController::class, 'show'])
    ->middleware(['can:view,project', 'project.activity'])
    ->name('projects.editor');

Route::prefix('api/v1')->name('api.')->group(function () {
    Route::post('/terms/accept', TermsAcceptController::class)->name('terms.accept');

    Route::post('/projects', [ProjectController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('projects.store');

    Route::delete('/projects/{project}', [ProjectController::class, 'destroy'])
        ->middleware(['can:delete,project', 'project.activity'])
        ->name('projects.destroy');

    Route::post('/projects/{project}/save', [ProjectSaveController::class, 'store'])
        ->middleware(['can:update,project', 'project.activity'])
        ->name('projects.save');

    Route::delete('/projects/{project}/save', [ProjectSaveController::class, 'destroy'])
        ->middleware(['can:update,project', 'project.activity'])
        ->name('projects.unsave');

    // Akses diperiksa di controller lewat proyek pemilik aset.
    Route::get('/assets/{asset}', [AssetController::class, 'show'])->name('assets.show');

    Route::get('/maintenance/prune-preview', [MaintenanceController::class, 'preview'])->name('maintenance.preview');
    Route::post('/maintenance/prune', [MaintenanceController::class, 'prune'])->name('maintenance.prune');
});
