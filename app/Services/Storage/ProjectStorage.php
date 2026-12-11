<?php

namespace App\Services\Storage;

use App\Enums\AssetKind;
use App\Models\Asset;
use App\Models\Project;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Satu-satunya pintu baca/tulis berkas proyek di disk privat.
 *
 * Path selalu dibentuk dari ID: `projects/<project-ulid>/<asset-ulid>.<ext>`. Tidak ada metode yang menerima
 * path atau nama berkas dari pengguna; asset dicari lewat ID dan harus milik proyek yang diminta.
 */
final class ProjectStorage
{
    /** Ekstensi yang diizinkan beserta MIME-nya. */
    public const EXTENSIONS = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'webp' => 'image/webp',
        'json' => 'application/json',
        'bin' => 'application/octet-stream',
    ];

    private const IMAGE_EXTENSIONS = ['png', 'jpg', 'webp'];

    public function disk(): Filesystem
    {
        return Storage::disk((string) config('menimpa.storage_disk', 'local'));
    }

    public static function directoryFor(Project $project): string
    {
        return 'projects/'.self::assertUlid($project->id);
    }

    /**
     * Simpan isi berkas sebagai asset baru (imutabel) milik proyek.
     *
     * @param  array<string, mixed>|null  $meta
     */
    public function store(
        Project $project,
        AssetKind $kind,
        string $contents,
        string $extension,
        ?array $meta = null,
        ?int $width = null,
        ?int $height = null,
    ): Asset {
        $extension = strtolower($extension);
        if (! array_key_exists($extension, self::EXTENSIONS)) {
            throw new InvalidArgumentException("Ekstensi berkas tidak diizinkan: {$extension}");
        }
        $this->assertContentMatches($contents, $extension);

        if (in_array($extension, self::IMAGE_EXTENSIONS, true) && ($width === null || $height === null)) {
            $size = @getimagesizefromstring($contents);
            if ($size !== false) {
                [$width, $height] = [$size[0], $size[1]];
            }
        }

        $id = strtolower((string) Str::ulid()); // sama dengan format HasUlids
        $path = self::directoryFor($project)."/{$id}.{$extension}";

        if (! $this->disk()->put($path, $contents)) {
            throw new RuntimeException('Gagal menulis berkas proyek.');
        }

        try {
            $asset = new Asset([
                'kind' => $kind,
                'path' => $path,
                'mime' => self::EXTENSIONS[$extension],
                'bytes' => strlen($contents),
                'width' => $width,
                'height' => $height,
                'sha256' => hash('sha256', $contents),
                'meta' => $meta,
            ]);
            $asset->id = $id;
            $asset->project_id = $project->id;
            $asset->save();
        } catch (Throwable $e) {
            $this->disk()->delete($path); // jangan tinggalkan berkas yatim
            throw $e;
        }

        return $asset;
    }

    /**
     * Cari asset berdasarkan ID; gagal (404) bila ID tidak valid atau bukan milik proyek.
     */
    public function find(Project $project, string $assetId): Asset
    {
        if (! Str::isUlid($assetId)) {
            throw (new ModelNotFoundException)->setModel(Asset::class, [$assetId]);
        }

        return Asset::query()->where('project_id', $project->id)->findOrFail(strtolower($assetId));
    }

    public function read(Asset $asset): string
    {
        $contents = $this->disk()->get($this->pathOf($asset));
        if ($contents === null) {
            throw new RuntimeException('Berkas proyek tidak ditemukan di disk.');
        }

        return $contents;
    }

    /**
     * @return resource
     */
    public function readStream(Asset $asset)
    {
        $stream = $this->disk()->readStream($this->pathOf($asset));
        if (! is_resource($stream)) {
            throw new RuntimeException('Berkas proyek tidak ditemukan di disk.');
        }

        return $stream;
    }

    public function exists(Asset $asset): bool
    {
        return $this->disk()->exists($this->pathOf($asset));
    }

    /**
     * Hapus berkas dan baris asset.
     */
    public function delete(Asset $asset): void
    {
        $this->disk()->delete($this->pathOf($asset));
        $asset->delete();
    }

    /**
     * Hapus seluruh folder berkas proyek (baris DB ikut terhapus lewat cascade saat proyek dihapus).
     */
    public function deleteProjectFiles(Project $project): void
    {
        $this->disk()->deleteDirectory(self::directoryFor($project));
    }

    /**
     * Path tersimpan diperiksa ulang agar baris DB yang rusak/termanipulasi tidak bisa menunjuk ke luar folder proyek.
     */
    private function pathOf(Asset $asset): string
    {
        $pattern = '#^projects/[0-9a-hjkmnp-tv-z]{26}/[0-9a-hjkmnp-tv-z]{26}\.('
            .implode('|', array_keys(self::EXTENSIONS)).')$#';
        $expectedPrefix = 'projects/'.$asset->project_id.'/'.$asset->id.'.';

        if (! preg_match($pattern, $asset->path) || ! str_starts_with($asset->path, $expectedPrefix)) {
            throw new RuntimeException('Path asset tidak valid.');
        }

        return $asset->path;
    }

    private function assertContentMatches(string $contents, string $extension): void
    {
        if (! in_array($extension, self::IMAGE_EXTENSIONS, true)) {
            return;
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        if ($mime !== self::EXTENSIONS[$extension]) {
            throw new InvalidArgumentException('Isi berkas tidak sesuai dengan jenisnya.');
        }
    }

    private static function assertUlid(string $id): string
    {
        if (! Str::isUlid($id)) {
            throw new InvalidArgumentException('ID proyek tidak valid.');
        }

        return $id;
    }
}
