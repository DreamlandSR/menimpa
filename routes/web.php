<?php

use App\Http\Controllers\Api\TermsAcceptController;
use App\Http\Controllers\TermsController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
| Semua route di sini memakai grup `web` (sesi + CSRF) dan EnsureTermsAccepted, kecuali yang dikecualikan
| di EnsureTermsAccepted::EXCEPT. Route yang memuat {project} WAJIB memakai `can:<aksi>,project`.
*/

Route::get('/', fn () => Inertia::render('Home', [
    'appVersion' => config('menimpa.version'),
]))->name('home');

Route::get('/ketentuan', [TermsController::class, 'show'])->name('terms.show');

Route::prefix('api/v1')->name('api.')->group(function () {
    Route::post('/terms/accept', TermsAcceptController::class)->name('terms.accept');
});
