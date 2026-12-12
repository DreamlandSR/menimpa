<?php

namespace App\Runs\Handlers;

use App\Enums\RegionGranularity;
use App\Enums\RegionSource;
use App\Models\ProcessingRun;
use App\Models\Project;
use App\Models\TextRegion;
use App\Runs\RunContext;
use App\Runs\RunFailure;
use App\Runs\RunHandler;
use App\Services\Storage\ProjectStorage;
use App\Services\Vision\VisionClient;
use App\Services\Vision\VisionException;
use Illuminate\Support\Facades\DB;

/**
 * Run `detect` (T-13): OCR gambar asli lewat vision /v1/detect, lalu simpan baris & kata ke text_regions.
 *
 * Idempoten: hasil OCR sebelumnya (source=ocr) diganti seluruhnya dalam satu transaksi; area manual tetap.
 * Teks OCR tidak pernah ditulis ke log.
 */
final class DetectText implements RunHandler
{
    /** Batas defensif agar jawaban vision yang tidak wajar tidak membanjiri tabel. */
    public const MAX_LINES = 200;

    public const MAX_WORDS_PER_LINE = 100;

    public function __construct(
        private readonly VisionClient $vision,
        private readonly ProjectStorage $storage,
    ) {}

    public static function rules(): array
    {
        return [];
    }

    public function handle(ProcessingRun $run, RunContext $context): array
    {
        $project = $run->loadMissing('project')->project;
        $assetId = $project->original_asset_id ?? throw new RunFailure('server_error', 'no_original');

        $png = $context->stage('read', fn () => $this->storage->read($this->storage->find($project, $assetId)));
        $context->progress(10);

        $result = $context->stage('vision', fn () => $this->vision->call('/v1/detect', files: ['image' => $png], rejectFallback: 'corrupt_image'));
        $context->record($this->visionTimings($result->data['timings'] ?? null));
        $lines = $this->lines($result->data, $project);
        $context->progress(80);

        $counts = $context->stage('save', fn () => $this->save($project, $lines));

        return [
            'lines' => $counts['lines'],
            'words' => $counts['words'],
        ];
    }

    /**
     * @return array<string, int>
     */
    private function visionTimings(mixed $timings): array
    {
        $out = [];
        foreach (['decode_ms' => 'ocr_decode_ms', 'det_ms' => 'ocr_det_ms', 'rec_ms' => 'ocr_rec_ms'] as $key => $name) {
            if (is_array($timings) && is_numeric($timings[$key] ?? null)) {
                $out[$name] = max(0, (int) $timings[$key]);
            }
        }

        return $out;
    }

    /**
     * Validasi & normalisasi jawaban vision.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{polygon: list<array{0: float, 1: float}>, text: string, score: float|null, words: list<array{polygon: list<array{0: float, 1: float}>, text: string, score: float|null}>}>
     */
    private function lines(array $data, Project $project): array
    {
        if (! isset($data['lines']) || ! is_array($data['lines'])) {
            throw VisionException::badResponse('detect_shape');
        }

        $lines = [];
        foreach (array_slice($data['lines'], 0, self::MAX_LINES) as $line) {
            $parsed = is_array($line) ? $this->region($line, $project) : null;
            if ($parsed === null) {
                throw VisionException::badResponse('detect_shape');
            }
            $words = [];
            foreach (array_slice(is_array($line['words'] ?? null) ? $line['words'] : [], 0, self::MAX_WORDS_PER_LINE) as $word) {
                $w = is_array($word) ? $this->region($word, $project) : null;
                if ($w !== null) {
                    $words[] = $w;
                }
            }
            $lines[] = [...$parsed, 'words' => $words];
        }

        return $lines;
    }

    /**
     * @param  array<mixed>  $raw
     * @return array{polygon: list<array{0: float, 1: float}>, text: string, score: float|null}|null
     */
    private function region(array $raw, Project $project): ?array
    {
        $polygon = $raw['polygon'] ?? null;
        if (! is_array($polygon) || count($polygon) !== 4) {
            return null;
        }
        $points = [];
        foreach (array_values($polygon) as $point) {
            if (! is_array($point) || count($point) !== 2 || ! is_numeric($point[0] ?? null) || ! is_numeric($point[1] ?? null)) {
                return null;
            }
            $points[] = [
                round(min(max((float) $point[0], 0.0), (float) $project->width), 1),
                round(min(max((float) $point[1], 0.0), (float) $project->height), 1),
            ];
        }
        $score = is_numeric($raw['score'] ?? null) ? round(min(max((float) $raw['score'], 0.0), 1.0), 3) : null;

        return [
            'polygon' => $points,
            'text' => mb_substr(is_string($raw['text'] ?? null) ? $raw['text'] : '', 0, TextRegion::MAX_TEXT_LENGTH),
            'score' => $score,
        ];
    }

    /**
     * @param  list<array{polygon: list<array{0: float, 1: float}>, text: string, score: float|null, words: list<array{polygon: list<array{0: float, 1: float}>, text: string, score: float|null}>}>  $lines
     * @return array{lines: int, words: int}
     */
    private function save(Project $project, array $lines): array
    {
        return DB::transaction(function () use ($project, $lines) {
            // Blok gabungan (T-14) yang memuat baris OCR ikut dibubarkan; area manual di dalamnya dilepas dulu
            // agar tidak terhapus berantai (FK parent_id cascade).
            $blocks = $project->textRegions()
                ->where('granularity', RegionGranularity::Block)
                ->where(fn ($q) => $q->where('source', RegionSource::Ocr)
                    ->orWhereHas('children', fn ($c) => $c->where('source', RegionSource::Ocr)))
                ->pluck('id');
            $project->textRegions()->whereIn('parent_id', $blocks)->where('source', RegionSource::Manual)->update(['parent_id' => null]);

            // Hapus anak dulu (kata → baris) agar FK parent_id tidak menghalangi.
            $old = $project->textRegions()->where('source', RegionSource::Ocr);
            (clone $old)->whereNotNull('parent_id')->delete();
            (clone $old)->delete();
            $project->textRegions()->whereIn('id', $blocks)->delete();

            // Baris satu per satu (butuh id untuk parent_id), kata sekaligus dalam satu INSERT.
            $order = 0;
            $now = now();
            $words = [];
            foreach ($lines as $line) {
                $parent = $project->textRegions()->create([
                    'source' => RegionSource::Ocr,
                    'granularity' => RegionGranularity::Line,
                    'polygon' => $line['polygon'],
                    'ocr_text' => $line['text'],
                    'ocr_score' => $line['score'],
                    'sort_order' => $order++,
                ]);
                foreach ($line['words'] as $word) {
                    $words[] = [
                        'project_id' => $project->id,
                        'source' => RegionSource::Ocr->value,
                        'granularity' => RegionGranularity::Word->value,
                        'parent_id' => $parent->id,
                        'polygon' => json_encode($word['polygon'], JSON_THROW_ON_ERROR),
                        'ocr_text' => $word['text'],
                        'ocr_score' => $word['score'],
                        'sort_order' => $order++,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
            foreach (array_chunk($words, 500) as $chunk) {
                TextRegion::query()->insert($chunk);
            }

            return ['lines' => count($lines), 'words' => count($words)];
        });
    }
}
