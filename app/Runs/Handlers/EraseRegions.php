<?php

namespace App\Runs\Handlers;

use App\Enums\AssetKind;
use App\Enums\RegionGranularity;
use App\Enums\RunType;
use App\Models\ProcessingRun;
use App\Models\Project;
use App\Models\TextRegion;
use App\Runs\RunContext;
use App\Runs\RunFailure;
use App\Runs\RunHandler;
use App\Runs\RunLauncher;
use App\Services\Inpaint\Inpainter;
use App\Services\Projects\RevisionHistory;
use App\Services\Settings\Preferences;
use App\Services\Storage\ProjectStorage;
use App\Services\Vision\VisionClient;
use App\Services\Vision\VisionException;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Run `erase` (T-16, EraseRegionsJob): hapus teks area terpilih, atau semua teks.
 *
 * Per metode (dan warna) area dikelompokkan: masker per huruf (/v1/mask/text, sama seperti run `mask`), lalu
 * /v1/inpaint tahap cepat (`cv_ns`, atau warna rata). Masker & patch disimpan sebagai asset imutabel dan
 * ditambahkan ke dokumen sebagai SATU revisi baru (bisa diurungkan). Untuk metode Otomatis, run `refine`
 * (antrean `refine`) lalu mengganti patch cepat dengan hasil LaMa bila area belum diubah.
 *
 * "Hapus semua teks" (`all`): area yang sudah terdeteksi dipakai; bila belum ada, OCR + masker dikerjakan
 * vision sekaligus (/v1/pipeline/detect-and-mask) dan baris hasil OCR ikut disimpan seperti run `detect`.
 */
final class EraseRegions implements RunHandler
{
    public const MAX_REGIONS = BuildMask::MAX_REGIONS;

    /** Batas area daun per masker (sama dengan vision /v1/mask/text). */
    public const MAX_LEAVES = 100;

    public function __construct(
        private readonly VisionClient $vision,
        private readonly ProjectStorage $storage,
        private readonly Preferences $preferences,
        private readonly BuildMask $masks,
        private readonly DetectText $detect,
        private readonly Inpainter $inpainter,
        private readonly RevisionHistory $history,
        private readonly RunLauncher $runs,
    ) {}

    public static function rules(): array
    {
        $method = ['sometimes', 'string', Rule::in(Inpainter::METHODS)];
        $color = ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'];

        return [
            'all' => ['sometimes', 'boolean'],
            'regions' => ['required_unless:params.all,true', 'prohibited_if:params.all,true', 'array', 'list', 'min:1', 'max:'.self::MAX_REGIONS],
            'regions.*' => ['array:id,method,color'],
            'regions.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'regions.*.method' => ['required', 'string', Rule::in(Inpainter::METHODS)],
            'regions.*.color' => $color,
            'method' => $method,
            'color' => $color,
            'dilate' => ['sometimes', 'nullable', 'integer', 'between:0,'.Preferences::MAX_MASK_DILATE],
        ];
    }

    public function handle(ProcessingRun $run, RunContext $context): array
    {
        $project = $run->loadMissing('project')->project;
        $params = $run->params ?? [];
        $dilate = is_numeric($params['dilate'] ?? null)
            ? max(0, min(Preferences::MAX_MASK_DILATE, (int) $params['dilate']))
            : $this->preferences->maskDilate();

        $originalId = $project->original_asset_id ?? throw new RunFailure('server_error', 'no_original');
        $image = $context->stage('read', fn () => $this->storage->read($this->storage->find($project, $originalId)));
        $context->progress(5);

        $detected = null;
        if (filter_var($params['all'] ?? false, FILTER_VALIDATE_BOOL)) {
            [$groups, $detected] = $this->allGroups($project, $image, $params, $dilate, $context);
        } else {
            $groups = $this->selectedGroups($project, (array) ($params['regions'] ?? []));
        }
        $context->progress(20);

        $entries = [];
        $refine = [];
        $maskPngs = [];
        $total = max(1, count($groups));
        foreach ($groups as $i => $group) {
            $mask = $group['mask'] ?? $this->mask($project, $image, $group['leaves'], $dilate, $context);
            $maskAsset = $context->stage('save', fn () => $this->storage->store($project, AssetKind::Mask, $mask, 'png', [
                'purpose' => 'erase',
                'run_id' => $run->id,
                'dilate' => $dilate,
                'region_ids' => $group['ids'],
            ], $project->width, $project->height));

            $vMethod = Inpainter::firstStage($group['method']);
            $out = $context->stage('vision', fn () => $this->inpainter->inpaint($project, $image, $mask, $vMethod, $group['color']));
            $context->record($out['timings']);
            if ($out['patches'] === []) {
                continue; // masker kosong: tidak ada yang perlu dihapus
            }
            $stored = $context->stage('save', fn () => $this->inpainter->store($project, $out['patches'], $vMethod, $maskAsset, [
                'run_id' => $run->id,
                'region_ids' => $group['ids'],
                'erase_method' => $group['method'],
            ]));
            $entries = [...$entries, ...$stored['entries']];
            $maskPngs[] = $mask;
            if ($group['method'] === 'auto') {
                $refine[] = [
                    'mask_asset_id' => $maskAsset->id,
                    'patch_asset_ids' => array_map(fn ($a) => $a->id, $stored['assets']),
                ];
            }
            $context->progress(20 + (int) (70 * ($i + 1) / $total));
        }

        if ($entries === []) {
            throw new RunFailure('nothing_to_erase', 'empty_mask');
        }

        $state = $context->stage('commit', function () use ($project, $entries, $maskPngs, $run) {
            try {
                return $this->history->apply($project, 'erase', function (array $document) use ($project, $entries, $maskPngs, $run) {
                    $document['patches'] = [...(array) ($document['patches'] ?? []), ...$entries];
                    // Masker kuas (T-17) ikut memuat area yang baru dihapus.
                    $mask = EraseMask::merged($project, is_array($document['mask'] ?? null) ? $document['mask'] : null, $maskPngs, $this->inpainter, $this->storage, $run->id);
                    if ($mask !== null) {
                        $document['mask'] = $mask;
                    }

                    return $document;
                });
            } catch (ValidationException) {
                throw new RunFailure('document_full', 'patches_limit');
            }
        });

        // Tahap 2 (LaMa) di antrean terpisah, setelah hasil cepat tersimpan & terlihat.
        $refineRuns = [];
        foreach ($refine as $params) {
            $refineRuns[] = $this->runs->launch($project, RunType::Refine, ['erase_run_id' => $run->id, ...$params])->id;
        }

        return [
            'revision' => $state?->seq,
            'patches' => count($entries),
            'regions' => array_merge(...array_map(
                fn ($g) => array_map(fn ($id) => ['id' => $id, 'method' => $g['method']], $g['ids']),
                $groups,
            )),
            'detected_lines' => $detected,
            'refine_run_ids' => $refineRuns,
        ];
    }

    /**
     * Area terpilih → kelompok per metode & warna (urut kemunculan pertama).
     *
     * @param  array<mixed>  $regions
     * @return list<array{method: string, color: string|null, ids: list<int>, leaves: list<TextRegion>, mask?: string}>
     */
    private function selectedGroups(Project $project, array $regions): array
    {
        $byKey = [];
        foreach ($regions as $item) {
            if (! is_array($item) || ! is_numeric($item['id'] ?? null)) {
                continue;
            }
            $method = in_array($item['method'] ?? null, Inpainter::METHODS, true) ? $item['method'] : 'auto';
            $color = $method === 'flat' && is_string($item['color'] ?? null) ? strtolower($item['color']) : null;
            $byKey["{$method}|{$color}"]['method'] = $method;
            $byKey["{$method}|{$color}"]['color'] = $color;
            $byKey["{$method}|{$color}"]['ids'][] = (int) $item['id'];
        }
        if ($byKey === []) {
            throw new RunFailure('regions_changed', 'erase_no_regions');
        }

        $groups = [];
        foreach ($byKey as $group) {
            [$leaves] = $this->masks->leaves($project, $group['ids']);
            $groups[] = [...$group, 'leaves' => $leaves];
        }

        return $groups;
    }

    /**
     * "Hapus semua teks": semua baris terdeteksi (OCR & manual) sebagai satu kelompok; tanpa area → pipeline.
     *
     * @param  array<string, mixed>  $params
     * @return array{0: list<array{method: string, color: string|null, ids: list<int>, leaves: list<TextRegion>, mask?: string}>, 1: int|null}
     */
    private function allGroups(Project $project, string $image, array $params, int $dilate, RunContext $context): array
    {
        $method = in_array($params['method'] ?? null, Inpainter::METHODS, true) ? $params['method'] : 'auto';
        $color = $method === 'flat' && is_string($params['color'] ?? null) ? strtolower($params['color']) : null;

        $lines = $project->textRegions()
            ->where('granularity', RegionGranularity::Line)
            ->orderBy('sort_order')
            ->limit(self::MAX_LEAVES + 1)
            ->get();
        if ($lines->count() > self::MAX_LEAVES) {
            throw new RunFailure('invalid_params', 'erase_too_many_lines');
        }
        if ($lines->isNotEmpty()) {
            $ids = $lines->map(fn (TextRegion $r) => $r->id)->values()->all();

            return [[['method' => $method, 'color' => $color, 'ids' => $ids, 'leaves' => $lines->values()->all()]], null];
        }

        $result = $context->stage('vision', fn () => $this->vision->call(
            '/v1/pipeline/detect-and-mask',
            ['dilate' => $dilate],
            ['image' => $image],
            rejectFallback: 'corrupt_image',
        ));
        $context->record($this->pipelineTimings($result->data['timings'] ?? null));
        $mask = $this->checkMask((string) $result->body, $project);
        $detected = $this->detect->lines($result->data, $project);
        if ($detected === []) {
            throw new RunFailure('nothing_to_erase', 'no_text_found');
        }
        $context->stage('save', fn () => $this->detect->save($project, $detected));
        $ids = $project->textRegions()->where('granularity', RegionGranularity::Line)->orderBy('sort_order')->pluck('id')->map(fn ($id) => (int) $id)->all();

        return [[['method' => $method, 'color' => $color, 'ids' => $ids, 'leaves' => [], 'mask' => $mask]], count($detected)];
    }

    /**
     * @param  list<TextRegion>  $leaves
     */
    private function mask(Project $project, string $image, array $leaves, int $dilate, RunContext $context): string
    {
        $result = $context->stage('vision', fn () => $this->vision->call(
            '/v1/mask/text',
            [
                'regions' => array_map(fn (TextRegion $r) => ['id' => $r->id, 'polygon' => $r->polygon], $leaves),
                'avoid' => $this->masks->avoid($project),
                'dilate' => $dilate,
            ],
            ['image' => $image],
            rejectFallback: 'invalid_params',
        ));
        $this->masks->summary($result, $project, $leaves); // memeriksa ukuran PNG & ringkasan
        $timings = $result->data['timings'] ?? null;
        if (is_array($timings) && is_numeric($timings['mask_ms'] ?? null)) {
            $context->record(['mask_ms' => (int) $timings['mask_ms']]);
        }

        return (string) $result->body;
    }

    private function checkMask(string $png, Project $project): string
    {
        $size = str_starts_with($png, "\x89PNG\r\n\x1a\n") ? @getimagesizefromstring($png) : false;
        if ($size === false || $size[0] !== $project->width || $size[1] !== $project->height) {
            throw VisionException::badResponse('mask_shape');
        }

        return $png;
    }

    /**
     * @return array<string, int>
     */
    private function pipelineTimings(mixed $timings): array
    {
        $out = [];
        foreach (['det_ms' => 'ocr_det_ms', 'rec_ms' => 'ocr_rec_ms', 'mask_ms' => 'mask_ms'] as $key => $name) {
            if (is_array($timings) && is_numeric($timings[$key] ?? null)) {
                $out[$name] = max(0, (int) $timings[$key]);
            }
        }

        return $out;
    }
}
