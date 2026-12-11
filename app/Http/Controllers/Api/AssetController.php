<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Services\Storage\ProjectStorage;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AssetController extends Controller
{
    /**
     * Sajikan berkas aset. Akses diperiksa lewat proyek pemiliknya (ProjectPolicy::view).
     * Aset imutabel, jadi aman di-cache lama di browser.
     */
    public function show(Asset $asset, ProjectStorage $storage): StreamedResponse
    {
        Gate::authorize('view', $asset->project);
        abort_unless($storage->exists($asset), 404);

        $stream = $storage->readStream($asset);

        return response()->stream(function () use ($stream) {
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => $asset->mime,
            'Content-Length' => (string) $asset->bytes,
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
