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
 * @property bool $italic
 * @property array<string, array{0: float, 1: float}>|null $axes rentang sumbu font variabel, mis. wght
 * @property bool $latin_ext punya huruf Latin beraksen (É, ñ, ...)
 * @property FontCategory $category
 * @property string $file relatif terhadap folder fonts/
 * @property string $sha256
 * @property string $license
 * @property string|null $version
 * @property string|null $designer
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
        'italic',
        'axes',
        'latin_ext',
        'category',
        'file',
        'sha256',
        'license',
        'version',
        'designer',
        'source_url',
        'alias_of',
        'features',
        'enabled',
    ];

    protected function casts(): array
    {
        return [
            'weight' => 'integer',
            'italic' => 'boolean',
            'axes' => 'array',
            'latin_ext' => 'boolean',
            'category' => FontCategory::class,
            'alias_of' => 'array',
            'features' => 'array',
            'enabled' => 'boolean',
        ];
    }
}
