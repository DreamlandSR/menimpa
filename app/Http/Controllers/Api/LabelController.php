<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Services\Projects\RevisionConflict;
use App\Services\Projects\RevisionHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LabelController extends Controller
{
    /**
     * Nonaktifkan label "Editan / Parodi" untuk proyek ini setelah konfirmasi eksplisit (T-26, US-17).
     */
    public function disable(Request $request, Project $project, RevisionHistory $history): JsonResponse
    {
        $validated = $request->validate([
            'confirm' => ['required', 'accepted'],
            'acknowledgement' => ['required', 'string', 'min:10', 'max:300'],
            'base_seq' => ['sometimes', 'integer', 'min:1'],
        ]);

        $baseSeq = isset($validated['base_seq']) ? (int) $validated['base_seq'] : null;

        try {
            $state = $history->disableLabel($project, $baseSeq);
        } catch (RevisionConflict $e) {
            return response()->json([
                'error' => ['code' => 'revision_conflict', 'message' => __('editor.errors.revision_conflict')],
                'history' => $e->state->toArray(),
            ], 409);
        }

        return response()->json(['history' => $state->toArray()]);
    }
}
