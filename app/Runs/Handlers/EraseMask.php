<?php

namespace App\Runs\Handlers;

use App\Enums\AssetKind;
use App\Enums\RunType;
use App\Models\Asset;
use App\Models\ProcessingRun;
use App\Models\Project;
use App\Runs\RunContext;
use App\Runs\RunFailure;
use App\Runs\RunHandler;
use App\Runs\RunLauncher;
use App\Services\Inpaint\Inpainter;
use App\Services\Projects\RevisionHistory;
use App\Services\Storage\ProjectStorage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Run `erase_mask` (T-17, "Hapus ulang"): terapkan masker hapus yang diubah kuas.
 *
 * Masker dokumen (`mask.assetId`) dibandingkan dengan masker yang sudah diterapkan (`mask.appliedAssetId`, atau
 * gabungan masker patch). Vision hanya mengisi kelompok di dekat piksel yang berubah dan mengembalikan masker
 * "pulihkan" untuk piksel yang dikeluarkan dari masker. Semuanya masuk SATU revisi baru: entri pulihkan dulu, lalu
 * patch baru di atasnya; `mask.appliedAssetId` menjadi masker yang dipakai. Metode Otomatis memicu run `refine`
 * (LaMa, hanya kelompok yang sama) seperti hapus teks.
 */
final class EraseMask implements RunHandler
{
    public function __construct(
        private readonly ProjectStorage $storage,
        private readonly Inpainter $inpainter,
        private readonly RevisionHistory $history,
        private readonly RunLauncher $runs,
    ) {}

    public static function rules(): array
    {
        return [
            'method' => ['sometimes', 'string', Rule::in(Inpainter::METHODS)],
            'color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ];
    }

    public function handle(ProcessingRun $run, RunContext $context): array
    {
        $project = $run->loadMissing('project')->project;
        $params = $run->params ?? [];
        $method = in_array($params['method'] ?? null, Inpainter::METHODS, true) ? $params['method'] : 'auto';
        $color = $method === 'flat' && is_string($params['color'] ?? null) ? strtolower($params['color']) : null;

        $document = $this->history->state($project)->document;
        $mask = $document['mask'] ?? null;
        $maskId = is_array($mask) && is_string($mask['assetId'] ?? null) ? $mask['assetId'] : null;
        $previousIds = Inpainter::appliedMaskIds($document);
        if ($maskId === null || $previousIds === [$maskId]) {
            throw new RunFailure('mask_unchanged', 'mask_not_edited');
        }
        if (count($previousIds) > Inpainter::MAX_PREVIOUS) {
            throw new RunFailure('document_full', 'too_many_masks');
        }

        $originalId = $project->original_asset_id ?? throw new RunFailure('server_error', 'no_original');
        $maskAsset = $this->storage->find($project, $maskId);
        [$image, $desired, $previous] = $context->stage('read', fn () => [
            $this->storage->read($this->storage->find($project, $originalId)),
            $this->storage->read($maskAsset),
            array_map(fn (string $id) => $this->storage->read($this->storage->find($project, $id)), $previousIds),
        ]);
        $context->progress(15);

        $vMethod = Inpainter::firstStage($method);
        $out = $context->stage('vision', fn () => $this->inpainter->inpaint($project, $image, $desired, $vMethod, $color, previous: $previous));
        $context->record($out['timings']);
        if ($out['patches'] === [] && $out['restores'] === []) {
            throw new RunFailure('mask_unchanged', 'no_change');
        }
        $context->progress(70);

        $meta = ['run_id' => $run->id, 'erase_method' => $method];
        [$restores, $patches] = $context->stage('save', fn () => [
            $this->inpainter->storeRestores($project, $out['restores'], $meta),
            $this->inpainter->store($project, $out['patches'], $vMethod, $maskAsset, $meta),
        ]);

        $state = $context->stage('commit', function () use ($project, $maskId, $restores, $patches) {
            try {
                return $this->history->apply($project, 'erase_mask', function (array $document) use ($maskId, $restores, $patches) {
                    $document['patches'] = [...(array) ($document['patches'] ?? []), ...$restores['entries'], ...$patches['entries']];
                    // Masker yang sedang disunting tetap milik pengguna (bisa sudah disapu lagi selama run berjalan).
                    $current = $document['mask'] ?? null;
                    $document['mask'] = [
                        'assetId' => is_array($current) && is_string($current['assetId'] ?? null) ? $current['assetId'] : $maskId,
                        'appliedAssetId' => $maskId,
                    ];

                    return $document;
                });
            } catch (ValidationException) {
                foreach ([...$restores['assets'], ...$patches['assets']] as $asset) {
                    $this->storage->delete($asset);
                }
                throw new RunFailure('document_full', 'patches_limit');
            }
        });

        $refineRuns = [];
        if ($method === 'auto' && $patches['assets'] !== []) {
            $refineRuns[] = $this->runs->launch($project, RunType::Refine, [
                'erase_run_id' => $run->id,
                'mask_asset_id' => $maskId,
                'patch_asset_ids' => array_map(fn (Asset $a) => $a->id, $patches['assets']),
                'previous_asset_ids' => $previousIds,
            ])->id;
        }

        return [
            'revision' => $state?->seq,
            'patches' => count($patches['entries']),
            'restores' => count($restores['entries']),
            'changed' => $out['changed'],
            'refine_run_ids' => $refineRuns,
        ];
    }

    /**
     * Masker dokumen setelah hapus teks biasa (run `erase`) bila pengguna sudah memakai kuas: masker yang
     * disunting dan yang diterapkan sama-sama digabung dengan masker baru. Tanpa `mask` dokumen: tetap null
     * (masker = gabungan masker patch, yang sudah memuat masker baru).
     *
     * @param  array<string, mixed>|null  $mask
     * @param  list<string>  $added  isi PNG masker baru
     * @return array{assetId: string, appliedAssetId: string|null}|null
     */
    public static function merged(Project $project, ?array $mask, array $added, Inpainter $inpainter, ProjectStorage $storage, string $runId): ?array
    {
        if (! is_array($mask) || ! is_string($mask['assetId'] ?? null) || $added === []) {
            return null;
        }
        $store = function (string $id) use ($project, $added, $inpainter, $storage, $runId): string {
            $png = $inpainter->union($project, [$storage->read($storage->find($project, $id)), ...$added]);

            return $storage->store($project, AssetKind::Mask, $png, 'png', [
                'purpose' => 'brush',
                'run_id' => $runId,
            ], $project->width, $project->height)->id;
        };
        $applied = is_string($mask['appliedAssetId'] ?? null) ? $mask['appliedAssetId'] : null;
        $desired = $store($mask['assetId']);

        return [
            'assetId' => $desired,
            'appliedAssetId' => match ($applied) {
                null => null,
                $mask['assetId'] => $desired,
                default => $store($applied),
            },
        ];
    }
}
