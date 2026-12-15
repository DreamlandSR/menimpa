<?php

namespace App\Runs;

use App\Enums\RunType;
use InvalidArgumentException;

/**
 * Peta jenis run → handler + nama antrean. Jenis tanpa handler ditolak POST /runs (422 run_type_unsupported).
 *
 * Handler bawaan didaftarkan di DEFAULTS seiring tugas berikutnya (T-13 detect, T-15 mask, T-16 erase/refine, T-20 style, ...).
 * Antrean `refine` dipakai LaMa tahap 2 agar tidak menahan antrean utama (ARSITEKTUR §4.1).
 */
final class RunRegistry
{
    /** @var array<string, array{0: class-string<RunHandler>, 1: string}> */
    private const DEFAULTS = [
        'detect' => [Handlers\DetectText::class, 'default'],
        'mask' => [Handlers\BuildMask::class, 'default'],
        'erase' => [Handlers\EraseRegions::class, 'default'],
        'refine' => [Handlers\RefineInpaint::class, 'refine'],
        'erase_mask' => [Handlers\EraseMask::class, 'default'],
        'style' => [Handlers\EstimateStyle::class, 'default'],
        'export' => [Handlers\ExportImage::class, 'default'],
    ];

    /** @var array<string, array{0: class-string<RunHandler>, 1: string}> */
    private array $handlers = self::DEFAULTS;

    /**
     * @param  class-string<RunHandler>  $handler
     */
    public function register(RunType $type, string $handler, string $queue = 'default'): void
    {
        if (! is_subclass_of($handler, RunHandler::class)) {
            throw new InvalidArgumentException("{$handler} bukan RunHandler.");
        }
        $this->handlers[$type->value] = [$handler, $queue];
    }

    public function has(RunType $type): bool
    {
        return isset($this->handlers[$type->value]);
    }

    /**
     * @return class-string<RunHandler>
     */
    public function handler(RunType $type): string
    {
        return $this->entry($type)[0];
    }

    public function queue(RunType $type): string
    {
        return $this->entry($type)[1];
    }

    /**
     * @return list<string>
     */
    public function types(): array
    {
        return array_keys($this->handlers);
    }

    /**
     * @return array{0: class-string<RunHandler>, 1: string}
     */
    private function entry(RunType $type): array
    {
        return $this->handlers[$type->value] ?? throw new InvalidArgumentException("Run {$type->value} tidak punya handler.");
    }
}
