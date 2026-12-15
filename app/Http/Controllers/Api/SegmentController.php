<?php

namespace App\Http\Controllers\Api;

use App\Enums\AssetKind;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Project;
use App\Services\Storage\ProjectStorage;
use App\Services\Vision\VisionClient;
use App\Services\Vision\VisionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SegmentController extends Controller
{
    private const ULID_REGEX = 'regex:/^[0-9a-hjkmnp-tv-z]{26}$/';

    /**
     * Hitung (atau gunakan ulang) embedding MobileSAM untuk aset gambar proyek (T-27, ARSITEKTUR §4.3).
     */
    public function embed(Request $request, Project $project, ProjectStorage $storage, VisionClient $vision): JsonResponse
    {
        $validated = $request->validate([
            'asset_id' => ['sometimes', 'nullable', 'string', self::ULID_REGEX],
        ]);

        $source = $this->resolveSource($project, $storage, $validated['asset_id'] ?? null);
        $existing = $this->findEmbedding($project, $source);
        if ($existing !== null) {
            return response()->json([
                'ready' => true,
                'asset_id' => $existing->id,
                'cached' => true,
            ]);
        }

        [$asset, $cached] = $this->createEmbedding($project, $source, $storage, $vision);

        return response()->json([
            'ready' => true,
            'asset_id' => $asset->id,
            'cached' => $cached,
        ]);
    }

    /**
     * Prediksi masker objek dari titik +/- dan/atau kotak; mengirim ulang .npy bila cache vision kosong.
     */
    public function predict(Request $request, Project $project, ProjectStorage $storage, VisionClient $vision): JsonResponse
    {
        $validated = $request->validate([
            'asset_id' => ['sometimes', 'nullable', 'string', self::ULID_REGEX],
            'points' => ['sometimes', 'array', 'max:64'],
            'points.*.x' => ['required', 'numeric', 'between:0,'.$project->width],
            'points.*.y' => ['required', 'numeric', 'between:0,'.$project->height],
            'points.*.label' => ['required', 'integer', Rule::in([0, 1])],
            'box' => ['sometimes', 'nullable', 'array', 'size:4'],
            'box.*' => ['numeric', 'between:0,16384'],
        ]);

        $points = $validated['points'] ?? [];
        $box = $validated['box'] ?? null;
        if ($points === [] && $box === null) {
            return response()->json([
                'error' => ['code' => 'validation_failed', 'message' => 'Pilih minimal satu titik atau kotak.'],
            ], 422);
        }

        $source = $this->resolveSource($project, $storage, $validated['asset_id'] ?? null);
        $embedding = $this->findEmbedding($project, $source);
        if ($embedding === null) {
            [$embedding] = $this->createEmbedding($project, $source, $storage, $vision);
        }

        $sha256 = is_array($embedding->meta) ? (string) ($embedding->meta['image_sha256'] ?? $source->sha256) : $source->sha256;
        $params = [
            'sha256' => $sha256,
            'width' => (int) ($source->width ?? $project->width),
            'height' => (int) ($source->height ?? $project->height),
            'points' => array_map(static fn (array $p): array => [
                'x' => (float) $p['x'],
                'y' => (float) $p['y'],
                'label' => (int) $p['label'],
            ], $points),
            'box' => $box !== null ? array_map('floatval', $box) : null,
        ];

        try {
            $result = $vision->call('/v1/segment/predict', $params);
        } catch (VisionException $e) {
            if ($e->errorCode !== 'embedding_cache_miss') {
                throw $e;
            }
            $npyBytes = $storage->read($embedding);
            $result = $vision->call('/v1/segment/predict', $params, ['embedding' => $npyBytes]);
        }

        $maskAsset = $storage->store(
            $project,
            AssetKind::Mask,
            (string) $result->body,
            'png',
            [
                'purpose' => 'sam',
                'source_asset_id' => $source->id,
                'iou' => $result->data['iou'] ?? null,
                'area_px' => $result->data['area_px'] ?? null,
            ],
            $params['width'],
            $params['height'],
        );

        return response()->json([
            'asset' => [
                'id' => $maskAsset->id,
                'width' => $maskAsset->width,
                'height' => $maskAsset->height,
                'url' => route('api.assets.show', ['asset' => $maskAsset->id], false),
            ],
            'iou' => $result->data['iou'] ?? null,
            'area_px' => $result->data['area_px'] ?? null,
        ]);
    }

    private function resolveSource(Project $project, ProjectStorage $storage, ?string $assetId): Asset
    {
        $id = $assetId ?? $project->original_asset_id;
        abort_if($id === null, 422, 'Gambar asli proyek tidak ditemukan.');

        return $storage->find($project, $id);
    }

    private function findEmbedding(Project $project, Asset $source): ?Asset
    {
        return $project->assets()
            ->where('kind', AssetKind::SamEmbedding)
            ->where('meta->source_asset_id', $source->id)
            ->latest('created_at')
            ->first();
    }

    /**
     * @return array{0: Asset, 1: bool}
     */
    private function createEmbedding(Project $project, Asset $source, ProjectStorage $storage, VisionClient $vision): array
    {
        $imageBytes = $storage->read($source);
        $result = $vision->call('/v1/segment/embed', [], ['image' => $imageBytes]);

        $asset = $storage->store(
            $project,
            AssetKind::SamEmbedding,
            (string) $result->body,
            'bin',
            [
                'source_asset_id' => $source->id,
                'image_sha256' => $result->data['sha256'] ?? $source->sha256,
            ],
            $source->width,
            $source->height,
        );

        return [$asset, (bool) ($result->data['cached'] ?? false)];
    }
}
