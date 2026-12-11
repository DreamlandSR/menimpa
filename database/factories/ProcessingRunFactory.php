<?php

namespace Database\Factories;

use App\Enums\RunStatus;
use App\Enums\RunType;
use App\Models\ProcessingRun;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProcessingRun>
 */
class ProcessingRunFactory extends Factory
{
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'type' => RunType::Detect,
            'status' => RunStatus::Queued,
            'progress' => 0,
            'params' => [],
        ];
    }
}
