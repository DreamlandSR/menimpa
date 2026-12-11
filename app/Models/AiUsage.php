<?php

namespace App\Models;

use App\Enums\AiFeature;
use App\Enums\AiUsageStatus;
use Database\Factories\AiUsageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Catatan pemakaian fitur AI lewat 9router (angka saja, tanpa isi prompt/gambar).
 *
 * @property int $id
 * @property string|null $project_id
 * @property AiFeature $feature
 * @property string $model
 * @property int|null $input_tokens
 * @property int|null $output_tokens
 * @property int $duration_ms
 * @property AiUsageStatus $status
 * @property Carbon|null $created_at
 */
class AiUsage extends Model
{
    /** @use HasFactory<AiUsageFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $table = 'ai_usage';

    protected $fillable = ['project_id', 'feature', 'model', 'input_tokens', 'output_tokens', 'duration_ms', 'status'];

    protected function casts(): array
    {
        return [
            'feature' => AiFeature::class,
            'status' => AiUsageStatus::class,
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'duration_ms' => 'integer',
        ];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
