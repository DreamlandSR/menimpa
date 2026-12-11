<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AcceptTermsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Versi harus versi yang berlaku: mencegah persetujuan atas ketentuan lama yang masih terbuka di tab lain.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', Rule::in([(int) config('menimpa.terms_version')])],
            'agree' => ['required', 'accepted'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'version.in' => 'Ketentuan sudah diperbarui. Muat ulang halaman dan baca versi terbaru.',
            'agree.accepted' => 'Centang pernyataan persetujuan terlebih dahulu.',
            'agree.required' => 'Centang pernyataan persetujuan terlebih dahulu.',
        ];
    }
}
