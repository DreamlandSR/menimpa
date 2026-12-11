<?php

namespace Database\Factories;

use App\Enums\ProjectStatus;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Project>
 */
class ProjectFactory extends Factory
{
    public function definition(): array
    {
        return [
            'title' => 'Meme '.$this->faker->date('d-m-Y'),
            'status' => ProjectStatus::Active,
            'width' => 1920,
            'height' => 1080,
            'current_revision' => 0,
            'last_activity_at' => now(),
            'expires_at' => now()->addHours(config('menimpa.retention_hours')),
        ];
    }

    public function saved(): static
    {
        return $this->state(fn () => ['saved_at' => now(), 'expires_at' => null]);
    }

    public function expired(): static
    {
        return $this->state(fn () => [
            'status' => ProjectStatus::Expired,
            'last_activity_at' => now()->subDays(2),
            'expires_at' => now()->subDay(),
        ]);
    }
}
