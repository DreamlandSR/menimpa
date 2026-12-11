<?php

namespace Database\Factories;

use App\Enums\AiFeature;
use App\Enums\AiUsageStatus;
use App\Models\AiUsage;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiUsage>
 */
class AiUsageFactory extends Factory
{
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'feature' => AiFeature::Ideas,
            'model' => 'contoh/model-llm',
            'input_tokens' => 120,
            'output_tokens' => 80,
            'duration_ms' => 1500,
            'status' => AiUsageStatus::Ok,
        ];
    }
}
