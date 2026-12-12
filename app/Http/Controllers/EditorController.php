<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Services\Projects\Retention;
use App\Services\Projects\RevisionHistory;
use Inertia\Inertia;
use Inertia\Response;

class EditorController extends Controller
{
    /**
     * Editor: proyek + revisi aktif & ringkasan undo/redo (riwayat bertahan setelah muat ulang, US-13).
     * Middleware TouchProjectActivity sudah memperpanjang masa simpan sebelum halaman dirender.
     */
    public function show(Project $project, Retention $retention, RevisionHistory $history): Response
    {
        return Inertia::render('Editor', [
            'project' => HomeController::summary($project),
            'history' => $history->state($project)->toArray(),
            'strings' => __('projects', ['hours' => $retention->hours()]),
            'editorStrings' => __('editor'),
        ]);
    }
}
