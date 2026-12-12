<?php

namespace App\Runs\Handlers;

use App\Enums\AssetKind;
use App\Enums\RegionGranularity;
use App\Models\Asset;
use App\Models\ProcessingRun;
use App\Models\Project;
use App\Models\TextRegion;
use App\Runs\RunContext;
use App\Runs\RunFailure;
use App\Runs\RunHandler;
use App\Services\Settings\Preferences;
use App\Services\Storage\ProjectStorage;
use App\Services\Vision\VisionClient;
use App\Services\Vision\VisionException;
use App\Services\Vision\VisionResult;

/**
 * Run `mask` (T-15): masker teks per huruf untuk area terpilih lewat vision /v1/mask/text.
 *
 * Blok (T-14) dipecah ke baris anggotanya; semua baris lain di gambar dikirim sebagai `avoid` agar huruf
 * tetangga tidak dianggap latar. Hasil = satu PNG grayscale seukuran gambar (asset `mask`, imutabel) untuk
 * pratinjau lapisan masker di editor; run `erase` (T-16) membuat masker sendiri dengan cara yang sama.
 * Pratinjau lama dibuang, hanya beberapa terbaru yang disimpan.
 */
final class BuildMask implements RunHandler
{
    public const MAX_REGIONS = 50;

    /** Batas jumlah poligon `avoid` (sama dengan batas vision). */
    public const MAX_AVOID = 400;

    /** Pratinjau masker yang disimpan per proyek; run yang selesai belakangan tidak menghapus pratinjau terbaru. */
    public const KEEP_PREVIEWS = 3;

    private const PNG_MAGIC = "\x89PNG\r\n\x1a\n";

    public function __construct(
        private readonly VisionClient $vision,
        private readonly ProjectStorage $storage,
        private readonly Preferences $preferences,
    ) {}

    public static function rules(): array
    {
        return [
            'region_ids' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_REGIONS],
            'region_ids.*' => ['integer', 'min:1', 'distinct'],
            'dilate' => ['sometimes', 'nullable', 'integer', 'between:0,'.Preferences::MAX_MASK_DILATE],
        ];
    }

    public function handle(ProcessingRun $run, RunContext $context): array
    {
        $project = $run->loadMissing('project')->project;
        $params = $run->params ?? [];
        $ids = array_values(array_unique(array_map('intval', (array) ($params['region_ids'] ?? []))));
        $dilate = is_numeric($params['dilate'] ?? null)
            ? max(0, min(Preferences::MAX_MASK_DILATE, (int) $params['dilate']))
            : $this->preferences->maskDilate();

        [$leaves, $owner] = $this->leaves($project, $ids);
        $assetId = $project->original_asset_id ?? throw new RunFailure('server_error', 'no_original');
        $png = $context->stage('read', fn () => $this->storage->read($this->storage->find($project, $assetId)));
        $context->progress(10);

        $result = $context->stage('vision', fn () => $this->vision->call(
            '/v1/mask/text',
            [
                'regions' => array_map(fn (TextRegion $r) => ['id' => $r->id, 'polygon' => $r->polygon], $leaves),
                'avoid' => $this->avoid($project),
                'dilate' => $dilate,
            ],
            ['image' => $png],
            rejectFallback: 'invalid_params',
        ));
        $context->record($this->visionTimings($result->data['timings'] ?? null));
        $summary = $this->summary($result, $project, $leaves);
        $context->progress(80);

        $asset = $context->stage('save', function () use ($project, $result, $dilate, $ids, $summary) {
            $asset = $this->storage->store($project, AssetKind::Mask, (string) $result->body, 'png', [
                'purpose' => 'preview',
                'dilate' => $dilate,
                'region_ids' => $ids,
                'leaves' => array_values($summary),
            ], $project->width, $project->height);
            $this->prunePreviews($project);

            return $asset;
        });

        return [
            'asset_id' => $asset->id,
            'url' => route('api.assets.show', $asset, absolute: false),
            'width' => $project->width,
            'height' => $project->height,
            'dilate' => $dilate,
            'regions' => $this->perSelection($ids, $owner, $summary),
        ];
    }

    /**
     * Area terpilih → area daun yang dikirim ke vision (blok → baris anggotanya), plus pemetaan daun → pilihan.
     *
     * @param  list<int>  $ids
     * @return array{0: list<TextRegion>, 1: array<int, int>}
     */
    private function leaves(Project $project, array $ids): array
    {
        $selected = $project->textRegions()->whereIn('id', $ids)->with('children')->get()->keyBy('id');
        if ($ids === [] || $selected->count() !== count($ids)) {
            // Area dihapus/diganti (mis. deteksi ulang) setelah run dibuat.
            throw new RunFailure('regions_changed', 'mask_regions_missing');
        }

        $leaves = [];
        $owner = [];
        foreach ($ids as $id) {
            /** @var TextRegion $region */
            $region = $selected[$id];
            $members = $region->granularity === RegionGranularity::Block
                ? $region->children->sortBy('sort_order')->values()->all()
                : [$region];
            foreach ($members as $member) {
                if (! isset($owner[$member->id])) {
                    $owner[$member->id] = $id;
                    $leaves[] = $member;
                }
            }
        }
        if ($leaves === []) {
            throw new RunFailure('regions_changed', 'mask_no_leaves');
        }

        return [$leaves, $owner];
    }

    /**
     * Semua baris teks di gambar (OCR & manual): bukan latar bagi area mana pun.
     *
     * @return list<list<array{0: float, 1: float}>>
     */
    private function avoid(Project $project): array
    {
        return $project->textRegions()
            ->where('granularity', RegionGranularity::Line)
            ->orderBy('sort_order')
            ->limit(self::MAX_AVOID)
            ->get(['id', 'polygon'])
            ->map(fn (TextRegion $r) => $r->polygon)
            ->values()
            ->all();
    }

    /**
     * Periksa jawaban vision: PNG seukuran gambar asli + ringkasan untuk setiap area daun.
     *
     * @param  list<TextRegion>  $leaves
     * @return array<int, array{id: int, bbox: list<int>, low_confidence: bool, reason: string|null, parts: list<string>, background: string|null}>
     */
    private function summary(VisionResult $result, Project $project, array $leaves): array
    {
        $body = (string) $result->body;
        $size = str_starts_with($body, self::PNG_MAGIC) ? @getimagesizefromstring($body) : false;
        if ($size === false || $size[0] !== $project->width || $size[1] !== $project->height) {
            throw VisionException::badResponse('mask_shape');
        }
        $raw = $result->data['regions'] ?? null;
        if (! is_array($raw)) {
            throw VisionException::badResponse('mask_shape');
        }

        $byId = [];
        foreach ($raw as $item) {
            if (is_array($item) && is_int($item['id'] ?? null)) {
                $byId[$item['id']] = $item;
            }
        }

        $out = [];
        foreach ($leaves as $leaf) {
            $item = $byId[$leaf->id] ?? throw VisionException::badResponse('mask_shape');
            $bbox = is_array($item['bbox'] ?? null) && count($item['bbox']) === 4
                ? array_map(fn ($v) => (int) $v, array_values($item['bbox']))
                : [0, 0, 0, 0];
            $parts = array_values(array_filter(
                is_array($item['parts'] ?? null) ? $item['parts'] : [],
                fn ($p) => in_array($p, ['fill', 'outline', 'shadow'], true),
            ));
            $background = is_string($item['background'] ?? null) && preg_match('/^#[0-9a-f]{6}$/', $item['background'])
                ? $item['background']
                : null;
            $reason = is_string($item['reason'] ?? null) ? mb_substr($item['reason'], 0, 40) : null;

            $out[$leaf->id] = [
                'id' => $leaf->id,
                'bbox' => $bbox,
                'low_confidence' => ($item['low_confidence'] ?? true) !== false,
                'reason' => $reason,
                'parts' => $parts,
                'background' => $background,
            ];
        }

        return $out;
    }

    /**
     * Ringkasan per area terpilih (blok = gabungan baris anggotanya), urut sesuai pilihan.
     *
     * @param  list<int>  $ids
     * @param  array<int, int>  $owner
     * @param  array<int, array{id: int, bbox: list<int>, low_confidence: bool, reason: string|null, parts: list<string>, background: string|null}>  $summary
     * @return list<array{id: int, low_confidence: bool, parts: list<string>, background: string|null}>
     */
    private function perSelection(array $ids, array $owner, array $summary): array
    {
        $out = [];
        foreach ($ids as $id) {
            $items = array_values(array_filter($summary, fn ($item) => $owner[$item['id']] === $id));
            $out[] = [
                'id' => $id,
                'low_confidence' => array_reduce($items, fn (bool $c, $item) => $c || $item['low_confidence'], false),
                'parts' => array_values(array_unique(array_merge(...array_map(fn ($item) => $item['parts'], $items)))),
                'background' => $items[0]['background'] ?? null,
            ];
        }

        return $out;
    }

    private function prunePreviews(Project $project): void
    {
        $old = Asset::query()
            ->where('project_id', $project->id)
            ->where('kind', AssetKind::Mask)
            ->where('meta->purpose', 'preview')
            ->orderByDesc('id') // ULID: urut waktu dibuat
            ->offset(self::KEEP_PREVIEWS)
            ->limit(100) // sisa pratinjau lama; dibersihkan bertahap bila lebih
            ->get();
        foreach ($old as $asset) {
            $this->storage->delete($asset);
        }
    }

    /**
     * @return array<string, int>
     */
    private function visionTimings(mixed $timings): array
    {
        $out = [];
        foreach (['decode_ms' => 'mask_decode_ms', 'mask_ms' => 'mask_ms', 'encode_ms' => 'mask_encode_ms'] as $key => $name) {
            if (is_array($timings) && is_numeric($timings[$key] ?? null)) {
                $out[$name] = max(0, (int) $timings[$key]);
            }
        }

        return $out;
    }
}
