<?php

namespace App\Models;

use App\Enums\RegionGranularity;
use App\Enums\RegionSource;
use Database\Factories\TextRegionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Area teks hasil deteksi/manual pada gambar asli (poligon 4 titik dalam piksel gambar asli).
 *
 * @property int $id
 * @property string $project_id
 * @property RegionSource $source
 * @property RegionGranularity $granularity
 * @property int|null $parent_id
 * @property list<array{0: float|int, 1: float|int}> $polygon
 * @property string|null $ocr_text
 * @property string|null $ocr_score
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class TextRegion extends Model
{
    /** @use HasFactory<TextRegionFactory> */
    use HasFactory;

    /** Panjang maksimum isi teks lama (OCR atau ketikan manual). */
    public const MAX_TEXT_LENGTH = 500;

    protected $fillable = ['source', 'granularity', 'parent_id', 'polygon', 'ocr_text', 'ocr_score', 'sort_order'];

    protected function casts(): array
    {
        return [
            'source' => RegionSource::class,
            'granularity' => RegionGranularity::class,
            'polygon' => 'array',
            'ocr_score' => 'decimal:3',
            'sort_order' => 'integer',
        ];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<TextRegion, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<TextRegion, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }
}
