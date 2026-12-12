<?php

namespace App\Http\Requests;

use App\Services\Settings\Preferences;
use Illuminate\Foundation\Http\FormRequest;

class UpdateSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // aplikasi lokal satu pengguna; route dilindungi CSRF
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'auto_detect' => ['sometimes', 'boolean'],
            'mask_dilate' => ['sometimes', 'integer', 'between:0,'.Preferences::MAX_MASK_DILATE],
        ];
    }
}
