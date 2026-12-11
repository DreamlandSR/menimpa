<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveProjectRequest;
use App\Models\Project;
use App\Services\Projects\Retention;
use Illuminate\Http\JsonResponse;

class ProjectSaveController extends Controller
{
    /** Simpan permanen atas persetujuan eksplisit: tidak lagi ikut retensi otomatis. */
    public function store(SaveProjectRequest $request, Project $project): JsonResponse
    {
        $project->forceFill(['saved_at' => $project->saved_at ?? now(), 'expires_at' => null])->save();

        return response()->json(['saved_at' => $project->saved_at?->toIso8601String(), 'expires_at' => null]);
    }

    /** Batalkan simpan: proyek kembali ikut retensi, dihitung dari sekarang. */
    public function destroy(Project $project, Retention $retention): JsonResponse
    {
        $project->forceFill(['saved_at' => null])->save();
        $retention->touch($project);

        return response()->json(['saved_at' => null, 'expires_at' => $project->expires_at?->toIso8601String()]);
    }
}
