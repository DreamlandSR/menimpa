<?php

namespace App\Runs;

use App\Enums\RunStatus;
use App\Models\ProcessingRun;

/**
 * Alat bantu handler: progres, waktu per tahap (processing_runs.timings), dan titik periksa pembatalan.
 */
final class RunContext
{
    /** @var array<string, int> */
    private array $timings = [];

    public function __construct(private readonly ProcessingRun $run) {}

    /**
     * Catat progres (0–99; 100 hanya saat selesai) dan periksa pembatalan.
     *
     * @throws RunCancelled
     */
    public function progress(int $percent): void
    {
        $this->throwIfCancelled();
        $percent = max(0, min(99, $percent));
        if ($percent > $this->run->progress) {
            ProcessingRun::query()->whereKey($this->run->id)->where('status', RunStatus::Running)->update(['progress' => $percent]);
            $this->run->progress = $percent;
        }
    }

    /**
     * Kerjakan satu tahap dan catat durasinya sebagai `<nama>_ms`; pembatalan diperiksa sebelum tahap.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     *
     * @throws RunCancelled
     */
    public function stage(string $name, callable $work): mixed
    {
        $this->throwIfCancelled();
        $start = hrtime(true);
        try {
            return $work();
        } finally {
            $this->timings[$name.'_ms'] = ($this->timings[$name.'_ms'] ?? 0) + (int) round((hrtime(true) - $start) / 1e6);
        }
    }

    /**
     * Tambahkan waktu yang diukur di tempat lain (mis. tahap internal vision: `ocr_det_ms`).
     *
     * @param  array<string, int>  $timings
     */
    public function record(array $timings): void
    {
        foreach ($timings as $name => $ms) {
            $this->timings[$name] = ($this->timings[$name] ?? 0) + max(0, $ms);
        }
    }

    /**
     * @throws RunCancelled
     */
    public function throwIfCancelled(): void
    {
        // toBase(): nilai mentah dari DB (Eloquent value() menerapkan cast enum).
        $status = ProcessingRun::query()->whereKey($this->run->id)->toBase()->value('status');
        if ($status !== RunStatus::Running->value) {
            throw new RunCancelled;
        }
    }

    /**
     * @return array<string, int>
     */
    public function timings(): array
    {
        return $this->timings;
    }
}
