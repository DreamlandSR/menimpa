<?php

namespace App\Http\Controllers;

use App\Models\Project;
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
    public function show(Project $project, Retention $retention, RevisionHistory $history, TextRegions $regions, Preferences $preferences): Response
    {
        return Inertia::render('Editor', [
            'project' => HomeController::summary($project),
            'history' => $history->state($project)->toArray(),
            'detection' => $regions->state($project),
            'autoDetect' => $preferences->autoDetect(),
            'maskDilate' => $preferences->maskDilate(),
            'strings' => __('projects', ['hours' => $retention->hours()]),
            'editorStrings' => __('editor'),
            'runStrings' => __('runs'),
        ]);
    }
}
