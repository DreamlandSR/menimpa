<?php

namespace App\Models;

use App\Enums\AssetKind;
use Database\Factories\AssetFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Berkas imutabel milik proyek (asli, masker, patch, render, ekspor, …). Dibuat hanya lewat ProjectStorage.
 *
 * @property string $id
 * @property string $project_id
 * @property AssetKind $kind
 * @property string $path
 * @property string $mime
 * @property int $bytes
 * @property int|null $width
 * @property int|null $height
 * @property string $sha256
 * @property array<string, mixed>|null $meta
 * @property Carbon|null $created_at
 */
class Asset extends Model
{
    /** @use HasFactory<AssetFactory> */
    use HasFactory, HasUlids;

    public const UPDATED_AT = null;

    protected $fillable = ['kind', 'path', 'mime', 'bytes', 'width', 'height', 'sha256', 'meta'];

    protected function casts(): array
    {
        return [
            'kind' => AssetKind::class,
            'bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'meta' => 'array',
        ];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
