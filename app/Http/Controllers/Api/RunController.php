<?php

namespace App\Http\Controllers\Api;

use App\Enums\RunStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreRunRequest;
use App\Jobs\ProcessRun;
use App\Models\ProcessingRun;
use App\Models\Project;
use App\Runs\RunPresenter;
use App\Runs\RunRegistry;
use App\Services\Projects\Retention;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Run = proses berat lewat antrean (ARSITEKTUR §4, §6.2). Browser mem-polling GET /runs/{run}.
 */
class RunController extends Controller
{
    public function store(StoreRunRequest $request, Project $project, RunRegistry $registry): JsonResponse
    {
        $type = $request->runType();
        if (! $registry->has($type)) {
            return response()->json(['error' => [
                'code' => 'run_type_unsupported',
                'message' => RunPresenter::message('run_type_unsupported'),
            ]], 422);
        }

        $run = $project->runs()->create([
            'type' => $type,
            'status' => RunStatus::Queued,
            'params' => $request->params(),
        ]);

        ProcessRun::dispatch($run->id)->onQueue($registry->queue($type));

        return response()->json(['run' => RunPresenter::toArray($run->refresh())], 202);
    }

    public function show(ProcessingRun $run, Retention $retention): JsonResponse
    {
        $this->authorizeRun('view', $run, $retention);

        return response()->json(['run' => RunPresenter::toArray($run)]);
    }

    /**
     * Batalkan run yang belum selesai. Idempoten: run yang sudah berhenti dikembalikan apa adanya.
     * Job yang sedang berjalan berhenti di titik periksa berikutnya; hasilnya tidak disimpan.
     */
    public function cancel(ProcessingRun $run, Retention $retention): JsonResponse
    {
        $this->authorizeRun('update', $run, $retention);

        ProcessingRun::query()
            ->whereKey($run->id)
            ->whereIn('status', [RunStatus::Queued, RunStatus::Running])
            ->update(['status' => RunStatus::Cancelled, 'finished_at' => now()]);

        return response()->json(['run' => RunPresenter::toArray($run->refresh())], 202);
    }

    /** Route /runs/{run} tidak memuat {project}: otorisasi & retensi diperiksa lewat proyek pemiliknya. */
    private function authorizeRun(string $ability, ProcessingRun $run, Retention $retention): void
    {
        $project = $run->loadMissing('project')->project;
        Gate::authorize($ability, $project);
        abort_if($retention->isExpired($project), 404);
    }
}
