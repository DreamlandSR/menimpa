<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SaveProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // otorisasi lewat middleware can:update,project
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['consent' => ['required', 'accepted']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['consent.*' => __('projects.save.consent_required')];
    }
}
