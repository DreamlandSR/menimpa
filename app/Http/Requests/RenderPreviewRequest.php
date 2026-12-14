<?php

namespace App\Http\Requests;

use App\Domain\Document\DocumentSchema;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RenderPreviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $limits = DocumentSchema::limits();
        $maxCoord = (int) $limits['max_coordinate'];
        $maxText = (int) $limits['max_text_length'];

        return [
            'layer' => ['required', 'array'],
            'layer.text' => ['present', 'string', 'max:'.$maxText],
            'layer.quad' => ['required', 'array', 'size:4'],
            'layer.quad.*' => ['required', 'array', 'size:2'],
            'layer.quad.*.0' => ['required', 'numeric', 'min:0', 'max:'.$maxCoord],
            'layer.quad.*.1' => ['required', 'numeric', 'min:0', 'max:'.$maxCoord],
            'layer.font' => ['required', 'array'],
            'layer.font.id' => ['required', 'string', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'layer.fill' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}(?:[0-9a-fA-F]{2})?$/'],
            'layer.stroke' => ['nullable', 'array'],
            'layer.stroke.color' => ['required_with:layer.stroke', 'string', 'regex:/^#[0-9a-fA-F]{6}(?:[0-9a-fA-F]{2})?$/'],
            'layer.stroke.width' => ['required_with:layer.stroke', 'numeric', 'min:0', 'max:50'],
            'layer.shadow' => ['nullable', 'array'],
            'layer.shadow.color' => ['required_with:layer.shadow', 'string', 'regex:/^#[0-9a-fA-F]{6}(?:[0-9a-fA-F]{2})?$/'],
            'layer.shadow.dx' => ['required_with:layer.shadow', 'numeric', 'min:-200', 'max:200'],
            'layer.shadow.dy' => ['required_with:layer.shadow', 'numeric', 'min:-200', 'max:200'],
            'layer.shadow.blur' => ['required_with:layer.shadow', 'numeric', 'min:0', 'max:100'],
            'layer.align' => ['required', 'string', Rule::in(DocumentSchema::ALIGNS)],
            'layer.uppercase' => ['required', 'boolean'],
            'layer.tracking' => ['required', 'numeric', 'min:-1', 'max:2'],
            'layer.lineHeight' => ['required', 'numeric', 'min:0.5', 'max:3'],
            'layer.fit' => ['required', 'array'],
            'layer.fit.mode' => ['required', 'string', Rule::in(DocumentSchema::FIT_MODES)],
            'layer.fit.minSize' => ['required', 'integer', 'min:4', 'max:200'],
            'layer.fit.size' => ['required', 'numeric', 'min:4', 'max:2000'],
            'layer.texture' => ['sometimes', 'array'],
            'layer.texture.enabled' => ['required_with:layer.texture', 'boolean'],
            'layer.texture.strength' => ['required_with:layer.texture', 'numeric', 'min:0', 'max:1'],
        ];
    }
}
