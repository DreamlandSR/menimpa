<?php

namespace App\Models;

use App\Enums\RunStatus;
use App\Enums\RunType;
use Database\Factories\ProcessingRunFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Proses berat (> 3 dtk) yang dijalankan lewat antrean dan dipolling browser.
 *
 * @property string $id
 * @property string $project_id
 * @property RunType $type
 * @property RunStatus $status
 * @property int $progress
 * @property array<string, mixed>|null $params
 * @property array<string, mixed>|null $result
 * @property string|null $error_code
 * @property string|null $error_message
 * @property array<string, int|float>|null $timings
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 */
class ProcessingRun extends Model
{
    /** @use HasFactory<ProcessingRunFactory> */
    use HasFactory, HasUlids;

    public const UPDATED_AT = null;

    protected $fillable = [
        'type',
        'status',
        'progress',
        'params',
        'result',
        'error_code',
        'error_message',
        'timings',
        'started_at',
        'finished_at',
    ];

    protected $attributes = [
        'status' => 'queued',
        'progress' => 0,
    ];

    protected function casts(): array
    {
        return [
            'type' => RunType::class,
            'status' => RunStatus::class,
            'progress' => 'integer',
            'params' => 'array',
            'result' => 'array',
            'timings' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
