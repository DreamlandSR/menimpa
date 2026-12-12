<?php

namespace App\Services\Inpaint;

use App\Enums\AssetKind;
use App\Models\Asset;
use App\Models\Project;
use App\Services\Storage\ProjectStorage;
use App\Services\Vision\VisionClient;
use App\Services\Vision\VisionException;

/**
 * Jembatan ke vision /v1/inpaint (T-16): kirim gambar asli + masker, periksa patch RGBA yang kembali, simpan
 * sebagai asset `patch` imutabel, dan bentuk entri `patches` dokumen.
 *
 * Metode pengguna → metode vision: `auto` = `cv_ns` dulu lalu LaMa di run `refine`; `cv` = `cv_ns` saja;
 * `flat` = warna rata. Sumber patch di dokumen: `cv`, `flat`, `lama` (DocumentSchema::PATCH_SOURCES).
 */
final class Inpainter
{
    public const METHODS = ['auto', 'cv', 'flat'];

    /** Lebar tepi lembut patch di luar masker (px); di luar itu gambar asli tidak berubah. */
    public const FEATHER = 2;

    /** Batas defensif jumlah patch per panggilan (sama dengan vision). */
    public const MAX_PATCHES = 200;

    private const PNG_MAGIC = "\x89PNG\r\n\x1a\n";

    private const SOURCES = ['cv_ns' => 'cv', 'cv_telea' => 'cv', 'flat' => 'flat', 'lama' => 'lama'];

    public function __construct(
        private readonly VisionClient $vision,
        private readonly ProjectStorage $storage,
    ) {}

    /** Metode vision tahap pertama untuk metode pengguna. */
    public static function firstStage(string $method): string
    {
        return $method === 'flat' ? 'flat' : 'cv_ns';
    }

    /** Batas waktu panggilan LaMa (VISION_REFINE_TIMEOUT_SECONDS); < batas waktu job (120 dtk). */
    public static function refineTimeout(): int
    {
        return max(1, min(110, (int) config('services.vision.refine_timeout', 100)));
    }

    /**
     * @return array{patches: list<array{x: int, y: int, width: int, height: int, pixels: int, png: string}>, timings: array<string, int>}
     *
     * @throws VisionException
     */
    public function inpaint(Project $project, string $image, string $mask, string $method, ?string $color = null, ?int $timeout = null): array
    {
        $params = ['method' => $method, 'feather' => self::FEATHER];
        if ($method === 'flat' && $color !== null) {
            $params['color'] = $color;
        }
        $result = $this->vision->call('/v1/inpaint', $params, ['image' => $image, 'mask' => $mask], $timeout, 'invalid_params');

        $data = $result->data;
        if (($data['width'] ?? null) !== $project->width || ($data['height'] ?? null) !== $project->height
            || ! is_array($data['patches'] ?? null) || count($data['patches']) > self::MAX_PATCHES) {
            throw VisionException::badResponse('inpaint_shape');
        }

        $patches = [];
        foreach ($data['patches'] as $raw) {
            $patches[] = $this->patch($raw, $project);
        }

        return ['patches' => $patches, 'timings' => $this->timings($data['timings'] ?? null)];
    }

    /**
     * Simpan patch sebagai asset dan kembalikan entri dokumen `{assetId, x, y, source, maskAssetId}`.
     *
     * @param  list<array{x: int, y: int, width: int, height: int, pixels: int, png: string}>  $patches
     * @param  array<string, mixed>  $meta
     * @return array{entries: list<array{assetId: string, x: int, y: int, source: string, maskAssetId: string}>, assets: list<Asset>}
     */
    public function store(Project $project, array $patches, string $method, Asset $mask, array $meta): array
    {
        $source = self::SOURCES[$method] ?? 'cv';
        $entries = [];
        $assets = [];
        foreach ($patches as $i => $patch) {
            $asset = $this->storage->store($project, AssetKind::Patch, $patch['png'], 'png', [
                ...$meta,
                'method' => $method,
                'group' => $i,
                'pixels' => $patch['pixels'],
            ], $patch['width'], $patch['height']);
            $assets[] = $asset;
            $entries[] = [
                'assetId' => $asset->id,
                'x' => $patch['x'],
                'y' => $patch['y'],
                'source' => $source,
                'maskAssetId' => $mask->id,
            ];
        }

        return ['entries' => $entries, 'assets' => $assets];
    }

    /**
     * @return array{x: int, y: int, width: int, height: int, pixels: int, png: string}
     */
    private function patch(mixed $raw, Project $project): array
    {
        if (! is_array($raw)) {
            throw VisionException::badResponse('inpaint_shape');
        }
        foreach (['x', 'y', 'width', 'height'] as $key) {
            if (! is_int($raw[$key] ?? null) || $raw[$key] < 0) {
                throw VisionException::badResponse('inpaint_shape');
            }
        }
        $png = is_string($raw['png'] ?? null) ? base64_decode($raw['png'], true) : false;
        $size = is_string($png) && str_starts_with($png, self::PNG_MAGIC) ? @getimagesizefromstring($png) : false;
        if ($size === false || $size[0] !== $raw['width'] || $size[1] !== $raw['height']
            || $raw['width'] < 1 || $raw['height'] < 1
            || $project->width < $raw['x'] + $raw['width'] || $project->height < $raw['y'] + $raw['height']) {
            throw VisionException::badResponse('inpaint_shape');
        }

        return [
            'x' => $raw['x'],
            'y' => $raw['y'],
            'width' => $raw['width'],
            'height' => $raw['height'],
            'pixels' => is_int($raw['pixels'] ?? null) ? max(0, $raw['pixels']) : 0,
            'png' => $png,
        ];
    }

    /**
     * @return array<string, int>
     */
    private function timings(mixed $timings): array
    {
        $out = [];
        foreach (['decode_ms' => 'inpaint_decode_ms', 'inpaint_ms' => 'inpaint_ms', 'encode_ms' => 'inpaint_encode_ms'] as $key => $name) {
            if (is_array($timings) && is_numeric($timings[$key] ?? null)) {
                $out[$name] = max(0, (int) $timings[$key]);
            }
        }

        return $out;
    }
}
