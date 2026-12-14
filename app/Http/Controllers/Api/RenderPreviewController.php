<?php

namespace App\Http\Controllers\Api;

use App\Enums\AssetKind;
use App\Http\Controllers\Controller;
use App\Http\Requests\RenderPreviewRequest;
use App\Models\Font;
use App\Models\Project;
use App\Services\Storage\ProjectStorage;
use App\Services\Vision\VisionClient;
use App\Services\Vision\VisionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

class RenderPreviewController extends Controller
{
    /**
     * Render lapisan teks akurat lewat vision `/v1/render/text` (T-23, sinkron, dipanggil dengan debounce 600 ms).
     */
    public function store(
        RenderPreviewRequest $request,
        Project $project,
        VisionClient $vision,
        ProjectStorage $storage,
    ): JsonResponse {
        /** @var array<string, mixed> $layer */
        $layer = $request->validated('layer');
        $fontId = (string) $layer['font']['id'];

        if (! Font::query()->where('enabled', true)->whereKey($fontId)->exists()) {
            throw ValidationException::withMessages(['layer.font.id' => [__('validation.exists', ['attribute' => 'font'])]]);
        }

        $params = [
            'text' => (string) $layer['text'],
            'quad' => $layer['quad'],
            'font_id' => $fontId,
            'fill' => (string) $layer['fill'],
            'stroke' => $layer['stroke'] ?? null,
            'shadow' => $layer['shadow'] ?? null,
            'align' => (string) $layer['align'],
            'uppercase' => (bool) $layer['uppercase'],
            'tracking' => (float) $layer['tracking'],
            'line_height' => (float) $layer['lineHeight'],
            'fit' => [
                'mode' => (string) $layer['fit']['mode'],
                'min_size' => (int) $layer['fit']['minSize'],
                'size' => (float) $layer['fit']['size'],
            ],
            'texture' => [
                'enabled' => (bool) ($layer['texture']['enabled'] ?? true),
                'strength' => (float) ($layer['texture']['strength'] ?? 0.8),
            ],
        ];

        $files = [];
        if ($params['texture']['enabled'] && $params['texture']['strength'] > 0 && $project->original_asset_id !== null) {
            $files['image'] = $storage->read($storage->find($project, $project->original_asset_id));
        }

        try {
            $result = $vision->call('/v1/render/text', $params, $files, rejectFallback: 'invalid_params');
        } catch (VisionException $e) {
            return response()->json([
                'error' => ['code' => $e->errorCode, 'message' => $e->getMessage()],
            ], $e->status);
        }

        $png = $result->body;
        if ($png === null) {
            return response()->json([
                'error' => ['code' => 'vision_bad_response', 'message' => 'Jawaban layanan vision tidak valid.'],
            ], 502);
        }

        $width = max(1, (int) ($result->data['width'] ?? 1));
        $height = max(1, (int) ($result->data['height'] ?? 1));
        $asset = $storage->store($project, AssetKind::Render, $png, 'png', [
            'x' => (int) ($result->data['x'] ?? 0),
            'y' => (int) ($result->data['y'] ?? 0),
        ], $width, $height);

        return response()->json([
            'asset_id' => $asset->id,
            'url' => route('api.assets.show', $asset),
            'width' => $width,
            'height' => $height,
            'font_size' => (float) ($result->data['font_size'] ?? $layer['fit']['size']),
            'lines' => array_values((array) ($result->data['lines'] ?? [])),
            'overflow' => (bool) ($result->data['overflow'] ?? false),
            'missing_glyphs' => array_values((array) ($result->data['missing_glyphs'] ?? [])),
        ]);
    }
}
