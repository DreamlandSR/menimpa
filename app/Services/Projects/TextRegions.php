<?php

namespace App\Services\Projects;

use App\Enums\RunType;
use App\Models\Project;
use App\Models\TextRegion;
use App\Runs\RunLauncher;
use App\Runs\RunPresenter;

/**
 * Area teks proyek untuk browser: hasil deteksi (baris + kata) dan status run deteksi terakhir.
 */
final class TextRegions
{
    public function __construct(private readonly RunLauncher $runs) {}

    /**
     * @return list<array{id: int, source: string, granularity: string, parent_id: int|null, polygon: list<array{0: float|int, 1: float|int}>, text: string|null, score: float|null}>
     */
    public function list(Project $project): array
    {
        return $project->textRegions()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(static fn (TextRegion $r): array => [
                'id' => $r->id,
                'source' => $r->source->value,
                'granularity' => $r->granularity->value,
                'parent_id' => $r->parent_id,
                'polygon' => $r->polygon,
                'text' => $r->ocr_text,
                'score' => $r->ocr_score === null ? null : (float) $r->ocr_score,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{regions: list<array<string, mixed>>, detect_run: array<string, mixed>|null}
     */
    public function state(Project $project): array
    {
        $run = $this->runs->latest($project, RunType::Detect);

        return [
            'regions' => $this->list($project),
            'detect_run' => $run === null ? null : RunPresenter::toArray($run),
        ];
    }
}
