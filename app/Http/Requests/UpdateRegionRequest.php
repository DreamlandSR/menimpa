<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesPolygon;
use App\Models\TextRegion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** PATCH /projects/{p}/regions/{r}: ubah titik sudut dan/atau isi teks lama. */
class UpdateRegionRequest extends FormRequest
{
    use ValidatesPolygon;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...$this->polygonRules(required: false),
            'text' => ['sometimes', 'nullable', 'string', 'max:'.TextRegion::MAX_TEXT_LENGTH],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return $this->polygonMessages();
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $v) {
            if (! $this->has('polygon') && ! $this->has('text')) {
                $v->errors()->add('polygon', __('editor.region_errors.nothing_to_update'));
            }
            $this->checkPolygon($v);
        }];
    }

    /** @return array{polygon?: list<array{0: float, 1: float}>, ocr_text?: string|null} */
    public function changes(): array
    {
        $changes = [];
        if ($this->has('polygon')) {
            $changes['polygon'] = $this->polygon();
        }
        if ($this->has('text')) {
            $text = $this->input('text');
            $changes['ocr_text'] = is_string($text) && trim($text) !== '' ? trim($text) : null;
        }

        return $changes;
    }
}
