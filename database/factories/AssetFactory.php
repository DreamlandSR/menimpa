<?php

namespace Database\Factories;

use App\Enums\AssetKind;
use App\Models\Asset;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Hanya baris DB; berkasnya tidak dibuat. Untuk berkas nyata pakai ProjectStorage::store().
 *
 * @extends Factory<Asset>
 */
class AssetFactory extends Factory
{
    public function definition(): array
    {
        return [
            'id' => strtolower((string) Str::ulid()),
            'project_id' => Project::factory(),
            'kind' => AssetKind::Patch,
            'path' => fn (array $a): string => "projects/{$a['project_id']}/{$a['id']}.png",
            'mime' => 'image/png',
            'bytes' => 1024,
            'width' => 64,
            'height' => 64,
            'sha256' => hash('sha256', Str::random(16)),
            'meta' => null,
        ];
    }

    public function kind(AssetKind $kind): static
    {
        return $this->state(fn () => ['kind' => $kind]);
    }
}
