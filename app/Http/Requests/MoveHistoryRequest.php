<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class MoveHistoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // otorisasi lewat middleware can:update,project
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['base_seq' => ['sometimes', 'nullable', 'integer', 'min:0']];
    }

    public function baseSeq(): ?int
    {
        $value = $this->validated('base_seq');

        return $value === null ? null : (int) $value;
    }
}
