<?php

namespace Database\Factories;

use App\Enums\FontCategory;
use App\Models\Font;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Font>
 */
class FontFactory extends Factory
{
    public function definition(): array
    {
        $family = 'Contoh '.Str::title($this->faker->unique()->word());

        return [
            'id' => Str::slug($family).'-regular',
            'family' => $family,
            'style' => 'Regular',
            'weight' => 400,
            'category' => FontCategory::Sans,
            'file' => 'files/'.Str::slug($family).'/'.Str::slug($family).'-Regular.ttf',
            'license' => 'OFL-1.1',
            'source_url' => 'https://github.com/google/fonts',
            'alias_of' => null,
            'features' => null,
            'enabled' => true,
        ];
    }
}
