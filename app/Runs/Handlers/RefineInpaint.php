<?php

namespace App\Runs\Handlers;

use App\Models\Asset;
use App\Models\ProcessingRun;
use App\Models\Project;
use App\Runs\RunContext;
use App\Runs\RunFailure;
use App\Runs\RunHandler;
use App\Runs\RunSuperseded;
use App\Services\Inpaint\Inpainter;
use App\Services\Projects\HistoryState;
use App\Services\Projects\RevisionHistory;
use App\Services\Storage\ProjectStorage;
use Illuminate\Validation\ValidationException;

/**
 * Run `refine` (T-16, RefineInpaintJob, antrean `refine`): tahap 2 metode Otomatis.
 *
 * LaMa mengisi ulang masker yang sama dengan run `erase`; patch LaMa hanya menggantikan patch cepat bila area
 * belum diubah: semua patch cepat masih ada di revisi aktif dan tidak tertimpa patch lain sesudahnya. Selain itu
 * run berakhir `superseded` tanpa menyimpan apa pun (patch LaMa yang sempat disimpan dihapus lagi).
 * Pemeriksaan dilakukan sebelum LaMa (hemat CPU) dan sekali lagi di dalam transaksi penyimpanan.
 *
 * Dari hapus ulang (T-17): `previous_asset_ids` = masker yang sudah diterapkan saat itu, sehingga LaMa hanya
 * mengisi kelompok yang sama dengan tahap cepat.
 */
final class RefineInpaint implements RunHandler
{
    public function __construct(
        private readonly ProjectStorage $storage,
        private readonly Inpainter $inpainter,
        private readonly RevisionHistory $history,
    ) {}

    public static function rules(): array
    {
        return [
            'erase_run_id' => ['sometimes', 'string', 'size:26'],
            'mask_asset_id' => ['required', 'string', 'size:26'],
            'patch_asset_ids' => ['required', 'array', 'list', 'min:1', 'max:'.Inpainter::MAX_PATCHES],
            'patch_asset_ids.*' => ['string', 'size:26', 'distinct'],
            'previous_asset_ids' => ['sometimes', 'array', 'list', 'max:'.Inpainter::MAX_PREVIOUS],
            'previous_asset_ids.*' => ['string', 'size:26'],
        ];
    }

    public function handle(ProcessingRun $run, RunContext $context): array
    {
        $project = $run->loadMissing('project')->project;
        $params = $run->params ?? [];
        $maskId = is_string($params['mask_asset_id'] ?? null) ? $params['mask_asset_id'] : '';
        $replaced = array_values(array_filter((array) ($params['patch_asset_ids'] ?? []), 'is_string'));
        if ($replaced === []) {
            throw new RunFailure('invalid_params', 'refine_no_patches');
        }

        $current = $this->history->state($project)->document;
        if ($this->untouched($project, $current, $replaced) === null) {
            throw new RunSuperseded('area_changed');
        }

        $originalId = $project->original_asset_id ?? throw new RunFailure('server_error', 'no_original');
        $maskAsset = $this->storage->find($project, $maskId);
        $previousIds = array_values(array_filter((array) ($params['previous_asset_ids'] ?? []), 'is_string'));
        [$image, $mask, $previous] = $context->stage('read', fn () => [
            $this->storage->read($this->storage->find($project, $originalId)),
            $this->storage->read($maskAsset),
            array_map(fn (string $id) => $this->storage->read($this->storage->find($project, $id)), $previousIds),
        ]);
        $context->progress(10);

        $out = $context->stage('vision', fn () => $this->inpainter->inpaint($project, $image, $mask, 'lama', timeout: Inpainter::refineTimeout(), previous: $previous));
        $context->record($out['timings']);
        if ($out['patches'] === []) {
            throw new RunSuperseded('empty_mask');
        }
        $context->progress(85);

        $stored = $context->stage('save', fn () => $this->inpainter->store($project, $out['patches'], 'lama', $maskAsset, [
            'run_id' => $run->id,
            'replaces' => $replaced,
        ]));

        $state = $context->stage('commit', fn () => $this->commit($project, $replaced, $stored['entries']));

        if ($state === null) {
            foreach ($stored['assets'] as $asset) {
                $this->storage->delete($asset);
            }
            throw new RunSuperseded('area_changed');
        }

        return [
            'revision' => $state->seq,
            'patches' => count($stored['entries']),
            'replaced' => count($replaced),
        ];
    }

    /**
     * Ganti patch cepat dengan patch LaMa di revisi baru; null bila area sudah diubah (atau dokumen penuh).
     *
     * @param  list<string>  $replaced
     * @param  list<array{assetId: string, x: int, y: int, source: string, maskAssetId: string}>  $entries
     */
    private function commit(Project $project, array $replaced, array $entries): ?HistoryState
    {
        try {
            return $this->history->apply($project, 'refine', function (array $document) use ($project, $replaced, $entries) {
                $at = $this->untouched($project, $document, $replaced);
                if ($at === null) {
                    return null;
                }
                $patches = array_values(array_filter(
                    (array) $document['patches'],
                    fn ($p) => ! in_array(is_array($p) ? ($p['assetId'] ?? null) : null, $replaced, true),
                ));
                array_splice($patches, $at, 0, $entries);
                $document['patches'] = $patches;

                return $document;
            });
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * Posisi patch cepat pertama bila area belum diubah, selain itu null: semua patch yang akan diganti masih
     * ada di dokumen, dan tidak ada patch lain sesudahnya yang menimpa kotak gabungannya.
     *
     * @param  array<string, mixed>  $document
     * @param  list<string>  $replaced
     */
    private function untouched(Project $project, array $document, array $replaced): ?int
    {
        $patches = is_array($document['patches'] ?? null) ? array_values($document['patches']) : [];
        $ids = array_map(fn ($p) => is_array($p) && is_string($p['assetId'] ?? null) ? $p['assetId'] : null, $patches);
        $positions = [];
        foreach ($replaced as $id) {
            $at = array_search($id, $ids, true);
            if ($at === false) {
                return null; // diurungkan, atau diganti hapus/LaMa lain
            }
            $positions[] = (int) $at;
        }
        $first = min($positions);

        // Patch lain sesudah patch cepat pertama yang tumpang-tindih = area sudah diubah (mis. dihapus ulang).
        $later = [];
        foreach ($patches as $i => $patch) {
            if ($i > $first && ! in_array($ids[$i], $replaced, true) && $ids[$i] !== null) {
                $later[$ids[$i]] = $patch;
            }
        }
        if ($later !== []) {
            $boxes = $this->boxes($project, [...$replaced, ...array_keys($later)], $patches, $ids);
            $own = $this->union(array_intersect_key($boxes, array_flip($replaced)));
            foreach (array_keys($later) as $id) {
                if (isset($boxes[$id]) && $own !== null && $this->overlaps($boxes[$id], $own)) {
                    return null;
                }
            }
        }

        return $first;
    }

    /**
     * Kotak [x0, y0, x1, y1] tiap patch (posisi dari dokumen, ukuran dari asset).
     *
     * @param  list<string>  $wanted
     * @param  list<mixed>  $patches
     * @param  list<string|null>  $ids
     * @return array<string, array{0: int, 1: int, 2: int, 3: int}>
     */
    private function boxes(Project $project, array $wanted, array $patches, array $ids): array
    {
        $sizes = Asset::query()
            ->where('project_id', $project->id)
            ->whereIn('id', $wanted)
            ->get(['id', 'width', 'height'])
            ->keyBy('id');
        $out = [];
        foreach ($patches as $i => $patch) {
            $id = $ids[$i];
            if ($id === null || ! isset($sizes[$id]) || ! is_array($patch)) {
                continue;
            }
            $x = (int) ($patch['x'] ?? 0);
            $y = (int) ($patch['y'] ?? 0);
            $out[$id] = [$x, $y, $x + (int) $sizes[$id]->width, $y + (int) $sizes[$id]->height];
        }

        return $out;
    }

    /**
     * @param  array<string, array{0: int, 1: int, 2: int, 3: int}>  $boxes
     * @return array{0: int, 1: int, 2: int, 3: int}|null
     */
    private function union(array $boxes): ?array
    {
        if ($boxes === []) {
            return null;
        }

        return [
            min(array_column($boxes, 0)),
            min(array_column($boxes, 1)),
            max(array_column($boxes, 2)),
            max(array_column($boxes, 3)),
        ];
    }

    /**
     * @param  array{0: int, 1: int, 2: int, 3: int}  $a
     * @param  array{0: int, 1: int, 2: int, 3: int}  $b
     */
    private function overlaps(array $a, array $b): bool
    {
        return $a[0] < $b[2] && $b[0] < $a[2] && $a[1] < $b[3] && $b[1] < $a[3];
    }
}
