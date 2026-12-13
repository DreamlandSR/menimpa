<?php

namespace App\Http\Controllers\Api;

use App\Enums\AssetKind;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreMaskRequest;
use App\Models\Project;
use App\Services\Storage\ProjectStorage;
use Illuminate\Http\JsonResponse;

class MaskController extends Controller
{
    /**
     * Simpan masker dari kuas (T-17) sebagai asset `mask` imutabel. Dokumen tidak diubah di sini: editor lalu
     * menyimpan revisi yang merujuk asset ini (satu sapuan = satu langkah undo).
     */
    public function store(StoreMaskRequest $request, Project $project, ProjectStorage $storage): JsonResponse
    {
        $contents = $request->contents();
        $size = (array) getimagesizefromstring($contents);
        $restore = $request->input('purpose') === 'restore';
        $meta = $restore
            ? ['purpose' => 'restore', 'x' => $request->integer('x'), 'y' => $request->integer('y')]
            : ['purpose' => 'brush'];

        $asset = $storage->store($project, AssetKind::Mask, $contents, 'png', $meta, (int) $size[0], (int) $size[1]);

        return response()->json([
            'asset' => [
                'id' => $asset->id,
                'width' => $asset->width,
                'height' => $asset->height,
                'url' => route('api.assets.show', $asset),
            ],
        ], 201);
    }
}
