<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\HomeController;
use App\Http\Requests\MoveHistoryRequest;
use App\Http\Requests\StoreRevisionRequest;
use App\Models\Project;
use App\Services\Projects\RevisionConflict;
use App\Services\Projects\RevisionHistory;
use Illuminate\Http\JsonResponse;

/**
 * Revisi dokumen & undo/redo (ARSITEKTUR §6.2). Semua jawaban memuat keadaan riwayat lengkap (`history`)
 * agar editor cukup mengganti state-nya; 409 juga membawa keadaan terbaru untuk menyelaraskan tab yang tertinggal.
 */
class RevisionController extends Controller
{
    /** GET /projects/{p}: ringkasan proyek + revisi aktif (dipakai editor untuk menyelaraskan ulang). */
    public function show(Project $project, RevisionHistory $history): JsonResponse
    {
        return response()->json([
            'project' => HomeController::summary($project),
            'history' => $history->state($project)->toArray(),
        ]);
    }

    public function store(StoreRevisionRequest $request, Project $project, RevisionHistory $history): JsonResponse
    {
        try {
            $state = $history->commit($project, (int) $request->validated('base_seq'), (string) $request->validated('action'), $request->document());
        } catch (RevisionConflict $e) {
            return self::conflict($e);
        }

        return response()->json(['history' => $state->toArray()], 201);
    }

    public function undo(MoveHistoryRequest $request, Project $project, RevisionHistory $history): JsonResponse
    {
        try {
            return response()->json(['history' => $history->undo($project, $request->baseSeq())->toArray()]);
        } catch (RevisionConflict $e) {
            return self::conflict($e);
        }
    }

    public function redo(MoveHistoryRequest $request, Project $project, RevisionHistory $history): JsonResponse
    {
        try {
            return response()->json(['history' => $history->redo($project, $request->baseSeq())->toArray()]);
        } catch (RevisionConflict $e) {
            return self::conflict($e);
        }
    }

    private static function conflict(RevisionConflict $e): JsonResponse
    {
        return response()->json([
            'error' => ['code' => $e->errorCode, 'message' => __("editor.errors.{$e->errorCode}")],
            'history' => $e->state->toArray(),
        ], 409);
    }
}
