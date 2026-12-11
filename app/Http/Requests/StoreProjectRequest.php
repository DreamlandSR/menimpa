<?php

namespace App\Http\Requests;

use App\Rules\ImageMagicBytes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class StoreProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // aplikasi lokal satu pengguna; persetujuan ketentuan dicek middleware
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'image' => [
                'bail',
                'required',
                'file',
                'max:'.((int) config('menimpa.upload.max_mb') * 1024),
                new ImageMagicBytes,
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $mb = ['mb' => (int) config('menimpa.upload.max_mb')];

        return [
            'image.required' => __('upload.errors.required'),
            'image.file' => __('upload.errors.upload_failed'),
            'image.uploaded' => __('upload.errors.upload_failed'),
            'image.max' => __('upload.errors.file_too_large', $mb),
        ];
    }

    public function uploadedImage(): UploadedFile
    {
        /** @var UploadedFile $file */
        $file = $this->file('image');

        return $file;
    }
}
