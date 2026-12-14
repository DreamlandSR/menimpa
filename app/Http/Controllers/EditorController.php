<?php

namespace App\Http\Controllers;

use App\Enums\RunStatus;
use App\Enums\RunType;
use App\Http\Controllers\Api\FontController;
use App\Models\Font;
use App\Models\ProcessingRun;
use App\Models\Project;
use App\Runs\RunPresenter;
use App\Services\Fonts\FontLibrary;
use App\Services\Projects\Retention;
use App\Services\Projects\RevisionHistory;
use App\Services\Projects\TextRegions;
use App\Services\Settings\Preferences;
use Inertia\Inertia;
use Inertia\Response;

class EditorController extends Controller
{
    /**
     * Editor: proyek + revisi aktif & ringkasan undo/redo (riwayat bertahan setelah muat ulang, US-13).
     * Middleware TouchProjectActivity sudah memperpanjang masa simpan sebelum halaman dirender.
     */
    public function show(
        Project $project,
        Retention $retention,
        RevisionHistory $history,
        TextRegions $regions,
        Preferences $preferences,
        FontLibrary $library,
    ): Response {
        $fonts = FontController::enabled();

        return Inertia::render('Editor', [
            'project' => HomeController::summary($project),
            'history' => $history->state($project)->toArray(),
            'detection' => $regions->state($project),
            'autoDetect' => $preferences->autoDetect(),
            'maskDilate' => $preferences->maskDilate(),
            'erasing' => self::erasing($project),
            'styling' => self::styling($project),
            'fonts' => $fonts->map(fn (Font $font) => $library->payload($font))->values(),
            'fontStrings' => __('fonts'),
            'strings' => __('projects', ['hours' => $retention->hours()]),
            'editorStrings' => __('editor'),
            'runStrings' => __('runs'),
        ]);
    }

    /**
     * Run gaya (Timpa teks, T-20) yang masih berjalan.
     *
     * @return array<string, mixed>|null
     */
    public static function styling(Project $project): ?array
    {
        $run = $project->runs()
            ->where('type', RunType::Style)
            ->whereIn('status', [RunStatus::Queued, RunStatus::Running])
            ->latest('created_at')
            ->first();

        return $run === null ? null : RunPresenter::toArray($run);
    }

    /**
     * Run hapus/haluskan yang masih berjalan, agar indikator "sedang dihaluskan…" bertahan setelah muat ulang.
     *
     * @return array{erase_run: array<string, mixed>|null, erase_mask_run: array<string, mixed>|null, refine_runs: list<array<string, mixed>>}
     */
    public static function erasing(Project $project): array
    {
        $active = $project->runs()
            ->whereIn('type', [RunType::Erase, RunType::EraseMask, RunType::Refine])
            ->whereIn('status', [RunStatus::Queued, RunStatus::Running])
            ->orderBy('created_at')
            ->limit(50)
            ->get();
        $erase = $active->first(fn (ProcessingRun $run) => $run->type === RunType::Erase);
        $eraseMask = $active->first(fn (ProcessingRun $run) => $run->type === RunType::EraseMask);

        return [
            'erase_run' => $erase === null ? null : RunPresenter::toArray($erase),
            'erase_mask_run' => $eraseMask === null ? null : RunPresenter::toArray($eraseMask),
            'refine_runs' => $active
                ->filter(fn (ProcessingRun $run) => $run->type === RunType::Refine)
                ->map(fn (ProcessingRun $run) => RunPresenter::toArray($run))
                ->values()
                ->all(),
        ];
    }
}
