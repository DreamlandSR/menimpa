<?php

namespace App\Http\Requests\Concerns;

use App\Models\Project;
use App\Support\Geometry\Quad;
use Illuminate\Validation\Validator;

/**
 * Aturan poligon area teks: tepat 4 titik [x, y] numerik, di dalam batas gambar, tidak berpotongan,
 * dan tidak terlalu kecil (T-14).
 */
trait ValidatesPolygon
{
    /** @return array<string, mixed> */
    protected function polygonRules(bool $required): array
    {
        return [
            'polygon' => [$required ? 'required' : 'sometimes', 'array', 'list', 'size:4'],
            'polygon.*' => ['required', 'array', 'list', 'size:2'],
            'polygon.*.*' => ['required', 'numeric', 'between:-1000000,1000000'],
        ];
    }

    protected function checkPolygon(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty() || ! $this->has('polygon')) {
            return;
        }
        $project = $this->route('project');
        if (! $project instanceof Project) {
            return;
        }
        $problem = Quad::problem($this->polygon(), $project->width, $project->height);
        if ($problem !== null) {
            $validator->errors()->add('polygon', __("editor.region_errors.{$problem}"));
        }
    }

    /** @return list<array{0: float, 1: float}> */
    public function polygon(): array
    {
        /** @var array<array-key, list<int|float|string>> $raw */
        $raw = (array) $this->input('polygon', []);

        return array_map(fn (array $p): array => [round((float) $p[0], 1), round((float) $p[1], 1)], array_values($raw));
    }

    /** @return array<string, string> */
    protected function polygonMessages(): array
    {
        return [
            'polygon.*' => __('editor.region_errors.invalid_polygon'),
            'polygon.*.*' => __('editor.region_errors.invalid_polygon'),
            'polygon.*.*.*' => __('editor.region_errors.invalid_polygon'),
        ];
    }
}
