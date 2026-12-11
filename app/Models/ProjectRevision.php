<?php

namespace App\Models;

use Database\Factories\ProjectRevisionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Satu versi dokumen editor (lihat App\Domain\Document). Undo/redo = berpindah antar `seq`.
 *
 * @property int $id
 * @property string $project_id
 * @property int $seq
 * @property array<string, mixed> $document
 * @property string $action
 * @property Carbon|null $created_at
 */
class ProjectRevision extends Model
{
    /** @use HasFactory<ProjectRevisionFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = ['seq', 'document', 'action'];

    protected function casts(): array
    {
        return [
            'seq' => 'integer',
            'document' => 'array',
        ];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
