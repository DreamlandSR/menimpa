<?php

namespace App\Services\Projects;

use RuntimeException;

/**
 * 409: revisi dasar klien bukan revisi aktif (`revision_conflict`), atau tidak ada langkah untuk
 * di-undo/redo (`nothing_to_undo`/`nothing_to_redo`). Membawa keadaan terbaru agar klien bisa menyelaraskan diri.
 */
class RevisionConflict extends RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly HistoryState $state)
    {
        parent::__construct($errorCode);
    }
}
