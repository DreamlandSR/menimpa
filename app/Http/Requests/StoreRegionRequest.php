<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesPolygon;
use App\Models\TextRegion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** POST /projects/{p}/regions: area teks manual. */
class StoreRegionRequest extends FormRequest
{
    use ValidatesPolygon;

    public function authorize(): bool
    {
        return true; // can:update,project di route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...$this->polygonRules(required: true),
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
        return [fn (Validator $v) => $this->checkPolygon($v)];
    }

    public function text(): ?string
    {
        $text = $this->input('text');

        return is_string($text) && trim($text) !== '' ? trim($text) : null;
    }
}
