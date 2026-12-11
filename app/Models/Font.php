<?php

namespace App\Models;

use App\Enums\FontCategory;
use Database\Factories\FontFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Font berlisensi bebas dari fonts/manifest.json (OFL/Apache/UFL).
 *
 * @property string $id
 * @property string $family
 * @property string $style
 * @property int $weight
 * @property FontCategory $category
 * @property string $file
 * @property string $license
 * @property string $source_url
 * @property list<string>|null $alias_of
 * @property array<string, mixed>|null $features
 * @property bool $enabled
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Font extends Model
{
    /** @use HasFactory<FontFactory> */
    use HasFactory;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'family',
        'style',
        'weight',
        'category',
        'file',
        'license',
        'source_url',
        'alias_of',
        'features',
        'enabled',
    ];

    protected function casts(): array
    {
        return [
            'weight' => 'integer',
            'category' => FontCategory::class,
            'alias_of' => 'array',
            'features' => 'array',
            'enabled' => 'boolean',
        ];
    }
}
