<?php

namespace App\Enums;

/**
 * Status proses; `superseded` = hasil dibuang karena area sudah diubah pengguna.
 */
enum RunStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case Superseded = 'superseded';

    /** Run berhenti: tidak berubah lagi, browser berhenti mem-polling. */
    public function isTerminal(): bool
    {
        return ! in_array($this, [self::Queued, self::Running], true);
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
