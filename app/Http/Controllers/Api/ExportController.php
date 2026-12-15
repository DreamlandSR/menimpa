<?php

namespace App\Http\Controllers\Api;

use App\Enums\AssetKind;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Runs\Handlers\ExportImage;
use App\Services\Projects\Retention;
use App\Services\Storage\ProjectStorage;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportController extends Controller
{
    /**
     * Unduh hasil ekspor sebagai attachment (`menimpa-<tanggal>-<id>.png|jpg`).
     */
    public function show(Asset $asset, ProjectStorage $storage, Retention $retention): StreamedResponse
    {
        $project = $asset->project;
        Gate::authorize('view', $project);
        abort_if($retention->isExpired($project), 404);
        abort_unless($asset->kind === AssetKind::Export && $storage->exists($asset), 404);

        $stream = $storage->readStream($asset);
        $filename = ExportImage::downloadFilename($asset);

        return response()->stream(function () use ($stream) {
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => $asset->mime,
            'Content-Length' => (string) $asset->bytes,
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
