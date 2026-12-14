<?php

namespace App\Runs\Handlers;

use App\Domain\Document\DocumentSchema;
use App\Enums\RegionGranularity;
use App\Models\Font;
use App\Models\ProcessingRun;
use App\Models\Project;
use App\Models\TextRegion;
use App\Runs\RunContext;
use App\Runs\RunFailure;
use App\Runs\RunHandler;
use App\Services\Projects\RevisionHistory;
use App\Services\Storage\ProjectStorage;
use App\Services\Vision\VisionClient;
use App\Services\Vision\VisionException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Run `style` (T-20): "Timpa teks" pada area terpilih. Vision /v1/style/estimate membaca gaya teks asli
 * (warna isi, outline, bayangan, ukuran, tracking, line-height, rotasi, quad perspektif, perataan, kapitalisasi);
 * hasilnya mengisi lapisan teks di dokumen sebagai SATU revisi baru (bisa diurungkan).
 *
 * Satu area terpilih = satu lapisan (blok = beberapa baris). Lapisan yang sudah ada untuk area yang sama
 * diperbarui gayanya; teks, font, dan tekstur pilihan pengguna dipertahankan. Lapisan baru berisi teks asli
 * (OCR/teks area) sebagai titik awal penyuntingan, dengan font bawaan sampai pencocokan font (T-21) tersedia.
 */
final class EstimateStyle implements RunHandler
{
    public const MAX_REGIONS = BuildMask::MAX_REGIONS;

    /** Batas baris total per permintaan (sama dengan vision). */
    public const MAX_LINES = 100;

    public const DEFAULT_LINE_HEIGHT = 1.1;

    public const DEFAULT_MIN_SIZE = 12;

    public const DEFAULT_TEXTURE = ['enabled' => true, 'strength' => 0.8];

    public function __construct(
        private readonly VisionClient $vision,
        private readonly ProjectStorage $storage,
        private readonly BuildMask $masks,
        private readonly RevisionHistory $history,
    ) {}

    public static function rules(): array
    {
        return [
            'region_ids' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_REGIONS],
            'region_ids.*' => ['integer', 'min:1', 'distinct'],
        ];
    }

    public function handle(ProcessingRun $run, RunContext $context): array
    {
        $project = $run->loadMissing('project')->project;
        $ids = array_values(array_unique(array_map('intval', (array) (($run->params ?? [])['region_ids'] ?? []))));

        [$leaves, $owner] = $this->masks->leaves($project, $ids);
        if (count($leaves) > self::MAX_LINES) {
            throw new RunFailure('invalid_params', 'style_too_many_lines');
        }
        $selected = $project->textRegions()->whereIn('id', $ids)->with('children')->get()->keyBy('id');

        $assetId = $project->original_asset_id ?? throw new RunFailure('server_error', 'no_original');
        $image = $context->stage('read', fn () => $this->storage->read($this->storage->find($project, $assetId)));
        $context->progress(10);

        $groups = [];
        foreach ($ids as $id) {
            $lines = array_values(array_filter($leaves, fn (TextRegion $leaf) => $owner[$leaf->id] === $id));
            $groups[] = [
                'id' => $id,
                'lines' => array_map(fn (TextRegion $r) => array_filter([
                    'id' => $r->id,
                    'polygon' => $r->polygon,
                    'text' => $r->ocr_text !== null && $r->ocr_text !== '' ? mb_substr($r->ocr_text, 0, 500) : null,
                ], fn ($v) => $v !== null), $lines),
            ];
        }

        $avoid = $this->masks->avoid($project);
        $result = $context->stage('vision', fn () => $this->vision->call(
            '/v1/style/estimate',
            ['groups' => $groups, 'avoid' => $avoid],
            ['image' => $image],
            rejectFallback: 'invalid_params',
        ));
        $context->record($this->visionTimings($result->data['timings'] ?? null));
        $styles = $this->styles($result->data, $ids);
        $context->progress(55);

        /** @var list<string> $enabledFontIds */
        $enabledFontIds = Font::query()->where('enabled', true)->pluck('id')->all();
        $matchResult = $context->stage('font_match', fn () => $this->vision->call(
            '/v1/fonts/match',
            ['groups' => $groups, 'avoid' => $avoid, 'font_ids' => $enabledFontIds, 'top_k' => 5],
            ['image' => $image],
            rejectFallback: 'invalid_params',
        ));
        $context->record($this->visionTimings($matchResult->data['timings'] ?? null, 'match_'));
        $matches = $this->fontMatches($matchResult->data, $ids, $enabledFontIds);
        $context->progress(80);

        $font = $this->defaultFont();
        $summary = [];
        $state = $context->stage('commit', function () use ($project, $ids, $styles, $matches, $selected, $font, &$summary) {
            try {
                return $this->history->apply($project, 'style', function (array $document) use ($project, $ids, $styles, $matches, $selected, $font, &$summary) {
                    $layers = array_values((array) ($document['textLayers'] ?? []));
                    $summary = [];
                    foreach ($ids as $id) {
                        $style = $styles[$id];
                        $match = $matches[$id];
                        $index = self::layerIndex($layers, $id);
                        if ($index === null) {
                            $layers[] = self::newLayer($id, self::regionText($selected[$id]), $style, $match['candidates'][0] ?? $font, $match['candidates'], $project);
                            $index = count($layers) - 1;
                            $created = true;
                        } else {
                            $layers[$index] = self::restyle($layers[$index], $style, $project, $match['candidates']);
                            $created = false;
                        }
                        $summary[] = [
                            'region_id' => $id,
                            'layer_id' => $layers[$index]['id'],
                            'created' => $created,
                            'low_confidence' => $style['low_confidence'],
                            'reason' => $style['reason'],
                            'font_low_confidence' => $match['low_confidence'],
                            'font_reason' => $match['reason'],
                        ];
                    }
                    $document['textLayers'] = $layers;

                    return $document;
                });
            } catch (ValidationException) {
                throw new RunFailure('text_layers_full', 'text_layers_limit');
            }
        });

        return [
            'revision' => $state?->seq,
            'layers' => $summary,
        ];
    }

    /**
     * Indeks lapisan milik area ini (regionIds tepat [id]), atau null.
     *
     * @param  list<mixed>  $layers
     */
    public static function layerIndex(array $layers, int $regionId): ?int
    {
        foreach ($layers as $i => $layer) {
            if (is_array($layer) && ($layer['regionIds'] ?? null) === [$regionId]) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Teks awal lapisan: teks area (blok = baris-barisnya dipisah baris baru).
     */
    public static function regionText(TextRegion $region): string
    {
        $text = $region->granularity === RegionGranularity::Block
            ? $region->children->sortBy('sort_order')->map(fn (TextRegion $r) => (string) $r->ocr_text)->filter(fn ($t) => $t !== '')->implode("\n")
            : (string) $region->ocr_text;
        if ($text === '' && $region->ocr_text !== null) {
            $text = $region->ocr_text;
        }

        return mb_substr($text, 0, DocumentSchema::limits()['max_text_length']);
    }

    /**
     * @param  array<string, mixed>  $style
     * @param  list<string>  $candidates
     * @return array<string, mixed>
     */
    public static function newLayer(int $regionId, string $text, array $style, string $font, array $candidates, Project $project): array
    {
        $layer = [
            'id' => 'tl_'.Str::random(12),
            'regionIds' => [$regionId],
            'text' => $text,
            'quad' => [],
            'font' => ['id' => $font, 'candidates' => $candidates, 'rankSource' => 'local'],
            'fill' => '#ffffff',
            'stroke' => null,
            'shadow' => null,
            'align' => 'center',
            'uppercase' => self::isUppercase($text),
            'tracking' => 0,
            'lineHeight' => self::DEFAULT_LINE_HEIGHT,
            'fit' => ['mode' => 'auto', 'minSize' => self::DEFAULT_MIN_SIZE, 'size' => 32],
            'texture' => self::DEFAULT_TEXTURE,
            'renderAssetId' => null,
        ];

        return self::restyle($layer, $style, $project);
    }

    /**
     * Terapkan gaya hasil estimasi; teks, font, mode fit & tekstur pilihan pengguna tetap.
     *
     * @param  array<string, mixed>  $layer
     * @param  array<string, mixed>  $style
     * @param  list<string>  $candidates
     * @return array<string, mixed>
     */
    public static function restyle(array $layer, array $style, Project $project, array $candidates = []): array
    {
        $size = max(4.0, min(2000.0, (float) $style['font_size']));
        $fit = is_array($layer['fit'] ?? null) ? $layer['fit'] : ['mode' => 'auto', 'minSize' => self::DEFAULT_MIN_SIZE];
        $fit['size'] = round($size, 1);
        $fit['minSize'] = (int) max(4, min((int) ($fit['minSize'] ?? self::DEFAULT_MIN_SIZE), (int) floor($size)));
        $font = is_array($layer['font'] ?? null) ? $layer['font'] : ['id' => 'anton-regular', 'candidates' => [], 'rankSource' => 'local'];
        if ($candidates !== [] && (($font['candidates'] ?? []) === [] || ($font['rankSource'] ?? 'local') === 'local')) {
            $font['candidates'] = $candidates;
        }

        return [
            ...$layer,
            'font' => $font,
            'quad' => $style['quad'],
            'fill' => $style['fill'],
            'stroke' => $style['stroke'],
            'shadow' => $style['shadow'],
            'align' => $style['align'],
            'uppercase' => $style['uppercase'] ?? (bool) ($layer['uppercase'] ?? false),
            'tracking' => $style['tracking'],
            'lineHeight' => $style['line_height'] ?? (float) ($layer['lineHeight'] ?? self::DEFAULT_LINE_HEIGHT),
            'fit' => $fit,
            'renderAssetId' => null, // gaya berubah: hasil render lama tidak berlaku
        ];
    }

    public static function isUppercase(string $text): bool
    {
        $letters = preg_replace('/[^\p{L}]/u', '', $text) ?? '';

        return $letters !== '' && mb_strtoupper($letters) === $letters && mb_strtolower($letters) !== $letters;
    }

    /**
     * Periksa & rapikan jawaban vision ke rentang dokumen (DocumentValidator).
     *
     * @param  array<string, mixed>  $data
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    public function styles(array $data, array $ids): array
    {
        $raw = $data['groups'] ?? null;
        if (! is_array($raw)) {
            throw VisionException::badResponse('style_shape');
        }
        $byId = [];
        foreach ($raw as $item) {
            if (is_array($item) && is_int($item['id'] ?? null)) {
                $byId[$item['id']] = $item;
            }
        }

        $max = (float) DocumentSchema::limits()['max_coordinate'];
        $out = [];
        foreach ($ids as $id) {
            $g = $byId[$id] ?? throw VisionException::badResponse('style_shape');
            $quad = $g['quad'] ?? null;
            if (! is_array($quad) || count($quad) !== 4) {
                throw VisionException::badResponse('style_shape');
            }
            $points = [];
            foreach ($quad as $point) {
                if (! is_array($point) || count($point) !== 2 || ! is_numeric($point[0] ?? null) || ! is_numeric($point[1] ?? null)) {
                    throw VisionException::badResponse('style_shape');
                }
                $points[] = [self::clamp((float) $point[0], -$max, $max, 1), self::clamp((float) $point[1], -$max, $max, 1)];
            }

            $stroke = is_array($g['stroke'] ?? null) && self::color($g['stroke']['color'] ?? null) !== null
                ? ['color' => self::color($g['stroke']['color']), 'width' => self::clamp($g['stroke']['width'] ?? 0, 0, 100, 1)]
                : null;
            if ($stroke !== null && $stroke['width'] < 0.5) {
                $stroke = null;
            }
            $shadow = is_array($g['shadow'] ?? null) && self::color($g['shadow']['color'] ?? null) !== null
                ? [
                    'color' => self::color($g['shadow']['color']),
                    'dx' => self::clamp($g['shadow']['dx'] ?? 0, -500, 500, 1),
                    'dy' => self::clamp($g['shadow']['dy'] ?? 0, -500, 500, 1),
                    'blur' => self::clamp($g['shadow']['blur'] ?? 0, 0, 200, 1),
                ]
                : null;
            $lineHeight = $g['line_height'] ?? null;

            $out[$id] = [
                'quad' => $points,
                'fill' => self::color($g['fill'] ?? null) ?? '#ffffff',
                'stroke' => $stroke,
                'shadow' => $shadow,
                'align' => in_array($g['align'] ?? null, DocumentSchema::ALIGNS, true) ? $g['align'] : 'center',
                'uppercase' => is_bool($g['uppercase'] ?? null) ? $g['uppercase'] : null,
                'tracking' => self::clamp($g['tracking'] ?? 0, -1, 2, 2),
                'line_height' => is_numeric($lineHeight) ? self::clamp($lineHeight, 0.5, 3, 2) : null,
                'font_size' => self::clamp($g['font_size'] ?? 32, 4, 2000, 1),
                'low_confidence' => ($g['low_confidence'] ?? true) !== false,
                'reason' => is_string($g['reason'] ?? null) ? mb_substr($g['reason'], 0, 40) : null,
            ];
        }

        return $out;
    }

    private static function clamp(mixed $value, float $min, float $max, int $precision): float
    {
        $v = is_numeric($value) ? (float) $value : 0.0;
        if (! is_finite($v)) {
            $v = 0.0;
        }

        return round(max($min, min($max, $v)), $precision);
    }

    private static function color(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/', $value) ? strtolower($value) : null;
    }

    private function defaultFont(): string
    {
        $preferred = (string) config('menimpa.default_font', 'anton-regular');
        $enabled = Font::query()->where('enabled', true);
        if ((clone $enabled)->whereKey($preferred)->exists()) {
            return $preferred;
        }

        return (string) ($enabled->orderBy('family')->orderBy('weight')->value('id') ?? $preferred);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<int>  $ids
     * @param  list<string>  $enabledFontIds
     * @return array<int, array{candidates: list<string>, low_confidence: bool, reason: ?string}>
     */
    public function fontMatches(array $data, array $ids, array $enabledFontIds): array
    {
        $raw = $data['groups'] ?? null;
        if (! is_array($raw)) {
            throw VisionException::badResponse('font_match_shape');
        }
        $byId = [];
        foreach ($raw as $item) {
            if (is_array($item) && is_int($item['id'] ?? null)) {
                $byId[$item['id']] = $item;
            }
        }
        $allowed = array_flip($enabledFontIds);
        $max = (int) DocumentSchema::limits()['max_font_candidates'];
        $out = [];
        foreach ($ids as $id) {
            $g = $byId[$id] ?? null;
            if (! is_array($g)) {
                throw VisionException::badResponse('font_match_group');
            }
            $candidates = [];
            foreach (is_array($g['candidates'] ?? null) ? $g['candidates'] : [] as $item) {
                $fid = is_array($item) ? ($item['id'] ?? null) : $item;
                if (is_string($fid) && isset($allowed[$fid]) && ! in_array($fid, $candidates, true)) {
                    $candidates[] = $fid;
                    if (count($candidates) >= min(5, $max)) {
                        break;
                    }
                }
            }
            $out[$id] = [
                'candidates' => $candidates,
                'low_confidence' => ($g['low_confidence'] ?? false) === true || $candidates === [],
                'reason' => is_string($g['reason'] ?? null) ? mb_substr($g['reason'], 0, 40) : null,
            ];
        }

        return $out;
    }

    /**
     * @return array<string, int>
     */
    private function visionTimings(mixed $timings, string $prefix = ''): array
    {
        $out = [];
        foreach (['decode_ms' => 'style_decode_ms', 'style_ms' => 'style_ms', 'match_ms' => 'font_match_ms'] as $key => $name) {
            if (is_array($timings) && is_numeric($timings[$key] ?? null)) {
                $out[$prefix !== '' && $key === 'decode_ms' ? "{$prefix}{$key}" : $name] = max(0, (int) $timings[$key]);
            }
        }

        return $out;
    }
}
