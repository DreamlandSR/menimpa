<?php

namespace App\Http\Controllers;

use App\Models\Project;
use Inertia\Inertia;
use Inertia\Response;

class EditorController extends Controller
{
    /**
     * Sementara: menampilkan gambar yang sudah diunggah. Editor lengkap (Konva, revisi) dibangun di T-12.
     */
    public function show(Project $project): Response
    {
        return Inertia::render('Editor', [
            'project' => [
                'id' => $project->id,
                'width' => $project->width,
                'height' => $project->height,
                'expiresAt' => $project->expires_at?->toIso8601String(),
                'savedAt' => $project->saved_at?->toIso8601String(),
                'originalUrl' => $project->original_asset_id
                    ? route('api.assets.show', $project->original_asset_id, false)
                    : null,
            ],
        ]);
    }
}
