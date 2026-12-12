<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Isi dokumen divalidasi DocumentValidator di RevisionHistory (butuh proyek & revisi sebelumnya).
 */
class StoreRevisionRequest extends FormRequest
{
    /** Kunci aksi: teksnya di lang/id/editor.php `actions` (siap i18n). */
    public const ACTION_PATTERN = '/^[a-z][a-z0-9_.]{0,59}$/';

    public function authorize(): bool
    {
        return true; // otorisasi lewat middleware can:update,project
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'base_seq' => ['required', 'integer', 'min:0'],
            'action' => ['required', 'string', 'regex:'.self::ACTION_PATTERN],
            'document' => ['required', 'array'],
        ];
    }

    /** @return array<string, mixed> */
    public function document(): array
    {
        /** @var array<string, mixed> */
        return (array) $this->input('document');
    }
}
