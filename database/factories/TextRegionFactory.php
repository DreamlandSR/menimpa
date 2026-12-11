<?php

namespace Database\Factories;

use App\Enums\RegionGranularity;
use App\Enums\RegionSource;
use App\Models\Project;
use App\Models\TextRegion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TextRegion>
 */
class TextRegionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'source' => RegionSource::Ocr,
            'granularity' => RegionGranularity::Line,
            'parent_id' => null,
            'polygon' => [[100, 40], [900, 40], [900, 140], [100, 140]],
            'ocr_text' => 'TEKS CONTOH',
            'ocr_score' => '0.950',
            'sort_order' => 0,
        ];
    }
}
