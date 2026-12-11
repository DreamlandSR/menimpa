<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ConfirmPruneRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['confirm' => ['required', 'accepted']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['confirm.*' => __('settings.prune.confirm_required')];
    }
}
