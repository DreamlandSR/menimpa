<?php

namespace Database\Factories;

use App\Domain\Document\DefaultDocument;
use App\Models\Project;
use App\Models\ProjectRevision;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProjectRevision>
 */
class ProjectRevisionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'seq' => 1,
            'document' => DefaultDocument::forImageHeight(1080),
            'action' => 'Buat proyek',
        ];
    }
}
