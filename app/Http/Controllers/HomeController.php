<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Services\Projects\Retention;
use Inertia\Inertia;
use Inertia\Response;

class HomeController extends Controller
{
    private const LIST_LIMIT = 50;

    public function __invoke(Retention $retention): Response
    {
        $projects = $retention->visible()->limit(self::LIST_LIMIT)->get()
            ->map(fn (Project $p) => self::summary($p));

        return Inertia::render('Home', [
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
            'projects' => [
                'saved' => $projects->filter(fn ($p) => $p['savedAt'] !== null)->values(),
                'active' => $projects->filter(fn ($p) => $p['savedAt'] === null)->values(),
            ],
            'strings' => __('projects', ['hours' => $retention->hours()]),
        ]);
    }

    /**
     * Ringkasan proyek untuk daftar dan editor.
     *
     * @return array{id: string, width: int, height: int, savedAt: string|null, expiresAt: string|null, lastActivityAt: string, originalUrl: string|null, editorUrl: string}
     */
    public static function summary(Project $project): array
    {
        return [
            'id' => $project->id,
            'width' => $project->width,
            'height' => $project->height,
            'savedAt' => $project->saved_at?->toIso8601String(),
            'expiresAt' => $project->expires_at?->toIso8601String(),
            'lastActivityAt' => $project->last_activity_at->toIso8601String(),
            'originalUrl' => $project->original_asset_id
                ? route('api.assets.show', $project->original_asset_id, false)
                : null,
            'editorUrl' => route('projects.editor', $project, false),
        ];
    }
}
