<?php

use App\Http\Middleware\EnsureTermsAccepted;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\TouchProjectActivity;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['project.activity' => TouchProjectActivity::class]);

        $middleware->web(append: [
            HandleInertiaRequests::class,
            EnsureTermsAccepted::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // API (/api/*) selalu JSON dengan bentuk { "error": { "code", "message" } } (ARSITEKTUR §6).
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());

        $exceptions->render(function (ValidationException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json(['error' => [
                'code' => 'validation_failed',
                'message' => $e->validator->errors()->first() ?: 'Data yang dikirim tidak valid.',
                'fields' => $e->errors(),
            ]], $e->status);
        });

        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            [$code, $message] = match ($e->getStatusCode()) {
                403 => ['forbidden', 'Akses ditolak.'],
                404 => ['not_found', 'Data tidak ditemukan.'],
                405 => ['method_not_allowed', 'Metode tidak diizinkan.'],
                413 => ['payload_too_large', 'Data yang dikirim terlalu besar.'],
                419 => ['csrf_token_mismatch', 'Sesi kedaluwarsa. Muat ulang halaman lalu coba lagi.'],
                429 => ['too_many_requests', 'Terlalu banyak permintaan. Coba lagi sebentar lagi.'],
                default => ['http_error', 'Permintaan tidak dapat diproses.'],
            };

            return response()->json(['error' => ['code' => $code, 'message' => $message]], $e->getStatusCode(), $e->getHeaders());
        });

        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*') || $e instanceof HttpExceptionInterface || $e instanceof ValidationException) {
                return null;
            }

            // Rincian hanya di log; respons tidak pernah memuat pesan exception, path, atau rahasia.
            return response()->json(['error' => [
                'code' => 'server_error',
                'message' => 'Terjadi kesalahan di server. Coba lagi.',
            ]], 500);
        });
    })->create();
