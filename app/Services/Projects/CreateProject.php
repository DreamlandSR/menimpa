<?php

namespace App\Services\Projects;

use App\Domain\Document\DefaultDocument;
use App\Enums\AssetKind;
use App\Enums\ProjectStatus;
use App\Models\Project;
use App\Services\Storage\ProjectStorage;
use App\Services\Vision\NormalizedImage;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Membuat proyek dari gambar yang sudah dinormalisasi: baris proyek, aset `original` (PNG tanpa metadata),
 * dan revisi 1 berisi dokumen awal (label aktif). Semua atau tidak sama sekali.
 */
final class CreateProject
{
    public function __construct(private readonly ProjectStorage $storage) {}

    /**
     * @param  array<string, mixed>  $uploadMeta  info unggahan yang aman disimpan (tanpa nama berkas)
     */
    public function __invoke(NormalizedImage $image, array $uploadMeta = []): Project
    {
        $project = null;

        try {
            return DB::transaction(function () use ($image, $uploadMeta, &$project) {
                $now = now();
                $project = Project::create([
                    'status' => ProjectStatus::Active,
                    'width' => $image->width,
                    'height' => $image->height,
                    'last_activity_at' => $now,
                    'expires_at' => $now->copy()->addHours((int) config('menimpa.retention_hours')),
                ]);

                $original = $this->storage->store(
                    $project,
                    AssetKind::Original,
                    $image->png,
                    'png',
                    meta: [...$uploadMeta, 'normalize' => $image->meta],
                    width: $image->width,
                    height: $image->height,
                );

                $project->revisions()->create([
                    'seq' => 1,
                    'action' => 'create',
                    'document' => DefaultDocument::forImageHeight($image->height),
                ]);

                $project->forceFill(['original_asset_id' => $original->id, 'current_revision' => 1])->save();

                return $project;
            });
        } catch (Throwable $e) {
            if ($project instanceof Project) {
                $this->storage->deleteProjectFiles($project); // baris di-rollback; jangan tinggalkan berkas
            }
            throw $e;
        }
    }
}
