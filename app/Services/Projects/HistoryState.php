<?php

namespace App\Services\Projects;

/**
 * Revisi aktif + ringkasan undo/redo untuk editor. `action` = kunci aksi (teks di lang/id/editor.php `actions`).
 */
final readonly class HistoryState
{
    /**
     * @param  array<string, mixed>  $document
     */
    public function __construct(
        public int $seq,
        public array $document,
        public ?string $action,
        public ?string $undoAction,
        public ?string $redoAction,
        public int $undoSteps,
        public int $redoSteps,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'seq' => $this->seq,
            'document' => $this->document,
            'action' => $this->action,
            'undo' => ['available' => $this->undoSteps > 0, 'action' => $this->undoAction, 'steps' => $this->undoSteps],
            'redo' => ['available' => $this->redoSteps > 0, 'action' => $this->redoAction, 'steps' => $this->redoSteps],
        ];
    }
}
