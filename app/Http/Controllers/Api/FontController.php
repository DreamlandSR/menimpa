<?php

namespace App\Http\Controllers\Api;

use App\Enums\FontCategory;
use App\Http\Controllers\Controller;
use App\Http\Requests\FontIndexRequest;
use App\Models\Font;
use App\Services\Fonts\FontLibrary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class FontController extends Controller
{
    /**
     * Daftar font aktif, bisa disaring `q` (nama keluarga atau font populer yang dipadani) dan `category`.
     */
    public function index(FontIndexRequest $request, FontLibrary $library): JsonResponse
    {
        $q = trim((string) $request->validated('q', ''));
        $category = $request->validated('category');

        $fonts = self::enabled()->filter(function (Font $font) use ($q, $category): bool {
            if ($category !== null && $font->category->value !== $category) {
                return false;
            }
            if ($q === '') {
                return true;
            }
            $haystack = [$font->family, ...($font->alias_of ?? [])];

            return collect($haystack)->contains(fn (string $name) => mb_stripos($name, $q) !== false);
        });

        return response()->json([
            'fonts' => $fonts->map(fn (Font $font) => $library->payload($font))->values(),
            'aliases' => $library->aliases($fonts->keys()->all()),
            'categories' => FontCategory::values(),
        ]);
    }

    /**
     * Berkas font untuk FontFace. URL dengan `v` = versi berkas saat ini di-cache setahun (immutable).
     */
    public function file(Request $request, Font $font, FontLibrary $library): BinaryFileResponse
    {
        abort_unless($font->enabled, 404);
        $path = $library->path($font);
        abort_if($path === null, 404);

        $immutable = $font->sha256 !== '' && $request->query('v') === $library->fileVersion($font);
        $response = response()->file($path, [
            'Content-Type' => str_ends_with($font->file, '.otf') ? 'font/otf' : 'font/ttf',
            'Cache-Control' => $immutable ? 'public, max-age=31536000, immutable' : 'public, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        if ($font->sha256 !== '') {
            $response->setEtag($font->sha256);
        }

        return $response;
    }

    /**
     * @return Collection<string, Font>
     */
    public static function enabled(): Collection
    {
        return Font::query()
            ->where('enabled', true)
            ->orderBy('family')
            ->orderBy('italic')
            ->orderBy('weight')
            ->get()
            ->keyBy('id')
            ->toBase();
    }
}
