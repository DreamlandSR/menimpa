<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /projects/{p}/regions/merge: gabungkan ≥ 2 baris/area menjadi satu blok. */
class MergeRegionsRequest extends FormRequest
{
    public const MAX_REGIONS = 50;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'region_ids' => ['required', 'array', 'list', 'min:2', 'max:'.self::MAX_REGIONS],
            'region_ids.*' => ['required', 'integer', 'distinct'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['region_ids.*' => __('editor.region_errors.merge_invalid')];
    }

    /** @return list<int> */
    public function regionIds(): array
    {
        return array_values(array_map('intval', (array) $this->validated('region_ids')));
    }
}
