<?php

namespace App\Http\Requests;

use App\Models\Project;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Validator;

/**
 * POST /projects/{p}/masks (T-17): PNG masker dari kuas.
 *
 * `purpose=erase`: masker hapus utuh seukuran gambar (Tambah/Kurangi). `purpose=restore`: potongan sapuan
 * Pulihkan pada posisi `x, y` (harus muat di dalam gambar). Putih = masker, hitam = bukan.
 */
class StoreMaskRequest extends FormRequest
{
    /** Batas berkas (KB): masker 1080p hitam-putih biasanya < 100 KB. */
    public const MAX_KB = 8192;

    public const PURPOSES = ['erase', 'restore'];

    private const PNG_MAGIC = "\x89PNG\r\n\x1a\n";

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'image' => ['bail', 'required', 'file', 'max:'.self::MAX_KB],
            'purpose' => ['required', 'string', 'in:'.implode(',', self::PURPOSES)],
            'x' => ['required_if:purpose,restore', 'prohibited_unless:purpose,restore', 'integer', 'min:0'],
            'y' => ['required_if:purpose,restore', 'prohibited_unless:purpose,restore', 'integer', 'min:0'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'image.required' => __('editor.brush.errors.invalid_mask'),
            'image.file' => __('editor.brush.errors.invalid_mask'),
            'image.uploaded' => __('editor.brush.errors.invalid_mask'),
            'image.max' => __('editor.brush.errors.too_large'),
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $v) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }
            $size = $this->pngSize();
            /** @var Project $project */
            $project = $this->route('project');
            if ($size === null) {
                $v->errors()->add('image', __('editor.brush.errors.invalid_mask'));

                return;
            }
            [$w, $h] = $size;
            $fits = $this->input('purpose') === 'erase'
                ? $w === $project->width && $h === $project->height
                : $this->integer('x') + $w <= $project->width && $this->integer('y') + $h <= $project->height;
            if (! $fits) {
                $v->errors()->add('image', __('editor.brush.errors.wrong_size'));
            }
        }];
    }

    public function contents(): string
    {
        /** @var UploadedFile $file */
        $file = $this->file('image');

        return (string) file_get_contents($file->getRealPath());
    }

    /** @return array{0: int, 1: int}|null */
    private function pngSize(): ?array
    {
        $contents = $this->contents();
        if (! str_starts_with($contents, self::PNG_MAGIC)) {
            return null;
        }
        $size = @getimagesizefromstring($contents);
        if ($size === false || $size[2] !== IMAGETYPE_PNG || $size[0] < 1 || $size[1] < 1) {
            return null;
        }

        return [$size[0], $size[1]];
    }
}
