<?php

namespace App\Http\Controllers\Api;

use App\Enums\RunType;
use App\Http\Controllers\Controller;
use App\Http\Requests\MergeRegionsRequest;
use App\Http\Requests\StoreRegionRequest;
use App\Http\Requests\UpdateRegionRequest;
use App\Models\Project;
use App\Models\TextRegion;
use App\Runs\RunLauncher;
use App\Runs\RunPresenter;
use App\Services\Projects\TextRegions;
use Illuminate\Http\JsonResponse;

/**
 * Area teks (T-13 deteksi, T-14 manual/gabung/pisah). Pilihan area adalah status UI di browser, bukan revisi.
 * Setiap perubahan menjawab daftar lengkap terbaru (`regions`) + id area yang relevan, agar editor cukup
 * mengganti state-nya.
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

    /** POST /projects/{p}/regions → 201 {region_id, regions} */
    public function store(StoreRegionRequest $request, Project $project, TextRegions $regions): JsonResponse
    {
        $region = $regions->create($project, $request->polygon(), $request->text());

        return $this->state($project, $regions, ['region_id' => $region->id], 201);
    }

    /** PATCH /projects/{p}/regions/{r} → {region_id, regions} */
    public function update(UpdateRegionRequest $request, Project $project, TextRegion $region, TextRegions $regions): JsonResponse
    {
        $this->ensureOwned($project, $region);
        $regions->update($region, $request->changes());

        return $this->state($project, $regions, ['region_id' => $region->id]);
    }

    /** DELETE /projects/{p}/regions/{r} → {regions} */
    public function destroy(Project $project, TextRegion $region, TextRegions $regions): JsonResponse
    {
        $this->ensureOwned($project, $region);
        $regions->delete($region);

        return $this->state($project, $regions);
    }

    /** POST /projects/{p}/regions/merge → 201 {region_id, regions} */
    public function merge(MergeRegionsRequest $request, Project $project, TextRegions $regions): JsonResponse
    {
        $block = $regions->merge($project, $request->regionIds());

        return $this->state($project, $regions, ['region_id' => $block->id], 201);
    }

    /** POST /projects/{p}/regions/{r}/split → {region_ids, regions} */
    public function split(Project $project, TextRegion $region, TextRegions $regions): JsonResponse
    {
        $this->ensureOwned($project, $region);
        $ids = $regions->split($region);

        return $this->state($project, $regions, ['region_ids' => $ids]);
    }

    /** {region} tidak di-scope otomatis: area milik proyek lain = 404 (tidak membocorkan keberadaannya). */
    private function ensureOwned(Project $project, TextRegion $region): void
    {
        abort_unless($region->project_id === $project->id, 404);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function state(Project $project, TextRegions $regions, array $extra = [], int $status = 200): JsonResponse
    {
        return response()->json([...$extra, 'regions' => $regions->list($project)], $status);
    }
}
