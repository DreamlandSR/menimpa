<?php

namespace App\Models;

use App\Enums\ProjectStatus;
use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Satu gambar yang sedang diedit. Gambar asli tidak pernah ditimpa; editan = revisi dokumen + aset imutabel.
 *
 * @property string $id
 * @property int|null $owner_id
 * @property string|null $title
 * @property ProjectStatus $status
 * @property int $width
 * @property int $height
 * @property string|null $original_asset_id
 * @property int $current_revision
 * @property Carbon|null $saved_at
 * @property Carbon $last_activity_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'title',
        'status',
        'width',
        'height',
        'original_asset_id',
        'current_revision',
        'saved_at',
        'last_activity_at',
        'expires_at',
    ];

    protected $attributes = [
        'status' => 'active',
        'current_revision' => 0,
    ];

    protected function casts(): array
    {
        return [
            'status' => ProjectStatus::class,
            'width' => 'integer',
            'height' => 'integer',
            'current_revision' => 'integer',
            'saved_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /** @return HasMany<Asset, $this> */
    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class);
    }

    /** @return BelongsTo<Asset, $this> */
    public function originalAsset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'original_asset_id');
    }

    /** @return HasMany<TextRegion, $this> */
    public function textRegions(): HasMany
    {
        return $this->hasMany(TextRegion::class);
    }

    /** @return HasMany<ProjectRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(ProjectRevision::class);
    }

    /** @return HasMany<ProcessingRun, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(ProcessingRun::class);
    }

    public function isSaved(): bool
    {
        return $this->saved_at !== null;
    }
}
