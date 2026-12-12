<?php

namespace App\Runs;

use App\Enums\RunStatus;
use App\Enums\RunType;
use App\Jobs\ProcessRun;
use App\Models\ProcessingRun;
use App\Models\Project;

/**
 * Membuat run baru dan mengirim job-nya ke antrean yang tepat.
 */
final class RunLauncher
{
    public function __construct(private readonly RunRegistry $registry) {}

    /**
     * @param  array<string, mixed>  $params
     */
    public function launch(Project $project, RunType $type, array $params = []): ProcessingRun
    {
        $run = $project->runs()->create([
            'type' => $type,
            'status' => RunStatus::Queued,
            'params' => $params,
        ]);

        ProcessRun::dispatch($run->id)->onQueue($this->registry->queue($type));

        return $run->refresh();
    }

    /**
     * Run aktif (queued/running) jenis ini bila ada, agar klik ganda/muat ulang tidak menggandakan proses
     * yang hasilnya saling menimpa (mis. deteksi).
     */
    public function active(Project $project, RunType $type): ?ProcessingRun
    {
        return $project->runs()
            ->where('type', $type)
            ->whereIn('status', [RunStatus::Queued, RunStatus::Running])
            ->latest('created_at')
            ->first();
    }

    public function latest(Project $project, RunType $type): ?ProcessingRun
    {
        return $project->runs()->where('type', $type)->latest('created_at')->latest('id')->first();
    }
}
