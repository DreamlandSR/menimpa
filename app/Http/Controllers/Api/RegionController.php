<?php

namespace App\Http\Controllers\Api;

use App\Enums\RunType;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Runs\RunLauncher;
use App\Runs\RunPresenter;
use App\Services\Projects\TextRegions;
use Illuminate\Http\JsonResponse;

/**
 * Area teks hasil deteksi (T-13). Pilihan area adalah status UI di browser, bukan revisi.
 */
class RegionController extends Controller
{
    /** GET /projects/{p}/regions → {regions, detect_run} */
    public function index(Project $project, TextRegions $regions): JsonResponse
    {
        return response()->json($regions->state($project));
    }

    /**
     * POST /projects/{p}/detect: jalankan (ulang) deteksi. Bila deteksi masih berjalan, run itu yang
     * dikembalikan (200) agar klik ganda tidak membuat dua run yang hasilnya saling menimpa.
     */
    public function detect(Project $project, RunLauncher $runs): JsonResponse
    {
        $active = $runs->active($project, RunType::Detect);
        if ($active !== null) {
            return response()->json(['run' => RunPresenter::toArray($active)]);
        }

        return response()->json(['run' => RunPresenter::toArray($runs->launch($project, RunType::Detect))], 202);
    }
}
