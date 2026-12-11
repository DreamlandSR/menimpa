<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ConfirmPruneRequest;
use App\Services\Projects\ProjectPruner;
use Illuminate\Http\JsonResponse;

class MaintenanceController extends Controller
{
    /** Pratinjau "Bersihkan file lama": hanya proyek kedaluwarsa + folder yatim, tidak menghapus apa pun. */
    public function preview(ProjectPruner $pruner): JsonResponse
    {
        return response()->json($pruner->preview()->toArray());
    }

    public function prune(ConfirmPruneRequest $request, ProjectPruner $pruner): JsonResponse
    {
        return response()->json($pruner->prune()->toArray());
    }
}
