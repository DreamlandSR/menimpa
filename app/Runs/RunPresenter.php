<?php

namespace App\Runs;

use App\Models\ProcessingRun;

/**
 * Bentuk JSON run untuk browser (POST /projects/{p}/runs, GET /runs/{run}, POST /runs/{run}/cancel).
 * `params` tidak dikirim balik; `error.message` sudah aman (lang/id/runs.php).
 */
final class RunPresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function toArray(ProcessingRun $run): array
    {
        return [
            'id' => $run->id,
            'project_id' => $run->project_id,
            'type' => $run->type->value,
            'status' => $run->status->value,
            'progress' => $run->progress,
            'result' => $run->status->value === 'done' ? $run->result : null,
            'error' => $run->error_code === null ? null : [
                'code' => $run->error_code,
                'message' => $run->error_message ?? self::message($run->error_code),
            ],
            'timings' => $run->timings ?? (object) [],
            'created_at' => $run->created_at?->toIso8601String(),
            'started_at' => $run->started_at?->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
        ];
    }

    /** Pesan aman untuk kode galat; kode tak dikenal → pesan umum. */
    public static function message(string $code): string
    {
        $key = "runs.errors.{$code}";
        $message = __($key);

        return is_string($message) && $message !== $key ? $message : (string) __('runs.errors.server_error');
    }
}
