<?php

use App\Http\Controllers\Api\AssetController;
use App\Http\Controllers\Api\ExportController;
use App\Http\Controllers\Api\FontController;
use App\Http\Controllers\Api\LabelController;
use App\Http\Controllers\Api\MaintenanceController;
use App\Http\Controllers\Api\MaskController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\ProjectSaveController;
use App\Http\Controllers\Api\RegionController;
use App\Http\Controllers\Api\RenderPreviewController;
use App\Http\Controllers\Api\RevisionController;
use App\Http\Controllers\Api\RunController;
use App\Http\Controllers\Api\SegmentController;
use App\Http\Controllers\Api\SettingsController as ApiSettingsController;
use App\Http\Controllers\Api\TermsAcceptController;
use App\Http\Controllers\EditorController;
use App\Http\Controllers\FontsController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\StatusController;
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

Route::get('/status', [StatusController::class, 'show'])->name('status');

Route::get('/font', [FontsController::class, 'show'])->name('fonts');

Route::get('/proyek/{project}', [EditorController::class, 'show'])
    ->middleware(['can:view,project', 'project.activity'])
    ->name('projects.editor');

Route::prefix('api/v1')->name('api.')->group(function () {
    Route::post('/terms/accept', TermsAcceptController::class)->name('terms.accept');

    Route::post('/projects', [ProjectController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('projects.store');

    Route::get('/projects/{project}', [RevisionController::class, 'show'])
        ->middleware(['can:view,project', 'project.activity'])
        ->name('projects.show');

    Route::post('/projects/{project}/revisions', [RevisionController::class, 'store'])
        ->middleware(['can:update,project', 'project.activity', 'throttle:240,1'])
        ->name('revisions.store');

    Route::post('/projects/{project}/history/undo', [RevisionController::class, 'undo'])
        ->middleware(['can:update,project', 'project.activity', 'throttle:240,1'])
        ->name('history.undo');

    Route::post('/projects/{project}/history/redo', [RevisionController::class, 'redo'])
        ->middleware(['can:update,project', 'project.activity', 'throttle:240,1'])
        ->name('history.redo');

    Route::post('/projects/{project}/label/disable', [LabelController::class, 'disable'])
        ->middleware(['can:update,project', 'project.activity', 'throttle:60,1'])
        ->name('label.disable');

    Route::delete('/projects/{project}', [ProjectController::class, 'destroy'])
        ->middleware(['can:delete,project', 'project.activity'])
        ->name('projects.destroy');

    Route::post('/projects/{project}/save', [ProjectSaveController::class, 'store'])
        ->middleware(['can:update,project', 'project.activity'])
        ->name('projects.save');

    Route::delete('/projects/{project}/save', [ProjectSaveController::class, 'destroy'])
        ->middleware(['can:update,project', 'project.activity'])
        ->name('projects.unsave');

    Route::get('/projects/{project}/regions', [RegionController::class, 'index'])
        ->middleware(['can:view,project', 'project.activity'])
        ->name('regions.index');

    Route::middleware(['can:update,project', 'project.activity', 'throttle:240,1'])->group(function () {
        Route::post('/projects/{project}/regions', [RegionController::class, 'store'])->name('regions.store');
        Route::post('/projects/{project}/regions/merge', [RegionController::class, 'merge'])->name('regions.merge');
        Route::patch('/projects/{project}/regions/{region}', [RegionController::class, 'update'])
            ->whereNumber('region')->name('regions.update');
        Route::delete('/projects/{project}/regions/{region}', [RegionController::class, 'destroy'])
            ->whereNumber('region')->name('regions.destroy');
        Route::post('/projects/{project}/regions/{region}/split', [RegionController::class, 'split'])
            ->whereNumber('region')->name('regions.split');
    });

    Route::post('/projects/{project}/masks', [MaskController::class, 'store'])
        ->middleware(['can:update,project', 'project.activity', 'throttle:240,1'])
        ->name('masks.store');

    Route::post('/projects/{project}/render-preview', [RenderPreviewController::class, 'store'])
        ->middleware(['can:update,project', 'project.activity', 'throttle:240,1'])
        ->name('render-preview');

    Route::post('/projects/{project}/segment/embed', [SegmentController::class, 'embed'])
        ->middleware(['can:update,project', 'project.activity', 'throttle:60,1'])
        ->name('segment.embed');

    Route::post('/projects/{project}/segment/predict', [SegmentController::class, 'predict'])
        ->middleware(['can:update,project', 'project.activity', 'throttle:120,1'])
        ->name('segment.predict');

    Route::post('/projects/{project}/detect', [RegionController::class, 'detect'])
        ->middleware(['can:update,project', 'project.activity', 'throttle:30,1'])
        ->name('regions.detect');

    Route::post('/projects/{project}/runs', [RunController::class, 'store'])
        ->middleware(['can:update,project', 'project.activity', 'throttle:60,1'])
        ->name('runs.store');

    // Polling: akses & retensi diperiksa di controller lewat proyek pemilik run (tidak memperpanjang masa simpan).
    Route::get('/runs/{run}', [RunController::class, 'show'])->name('runs.show');
    Route::post('/runs/{run}/cancel', [RunController::class, 'cancel'])->name('runs.cancel');

    Route::patch('/settings', [ApiSettingsController::class, 'update'])->name('settings.update');

    Route::get('/status', [StatusController::class, 'api'])->middleware('throttle:30,1')->name('status');

    // Akses diperiksa di controller lewat proyek pemilik aset.
    Route::get('/assets/{asset}', [AssetController::class, 'show'])->name('assets.show');
    Route::get('/exports/{asset}', [ExportController::class, 'show'])->name('exports.download');

    Route::get('/fonts', [FontController::class, 'index'])->middleware('throttle:120,1')->name('fonts.index');
    // Tanpa EnsureTermsAccepted (aset statis untuk FontFace); berkas di-cache lama lewat URL berversi.
    Route::get('/fonts/{font}/file', [FontController::class, 'file'])
        ->where('font', '[a-z0-9-]+')
        ->name('fonts.file');

    Route::get('/maintenance/prune-preview', [MaintenanceController::class, 'preview'])->name('maintenance.preview');
    Route::post('/maintenance/prune', [MaintenanceController::class, 'prune'])->name('maintenance.prune');
});
