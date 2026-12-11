<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Services\Projects\Retention;
use Inertia\Inertia;
use Inertia\Response;

class EditorController extends Controller
{
    /**
     * Sementara: gambar yang diunggah + simpan proyek & sisa waktu. Editor lengkap (Konva, revisi) di T-12.
     * Middleware TouchProjectActivity sudah memperpanjang masa simpan sebelum halaman dirender.
     */
    public function show(Project $project, Retention $retention): Response
    {
        return Inertia::render('Editor', [
            'project' => HomeController::summary($project),
            'strings' => __('projects', ['hours' => $retention->hours()]),
        ]);
    }
}
