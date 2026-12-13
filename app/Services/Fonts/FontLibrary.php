<?php

namespace App\Services\Fonts;

use App\Enums\FontCategory;
use App\Models\Font;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Pustaka font bundel di folder `fonts/` (T-19): manifest dibangun oleh vision `tools/build_fonts.py`
 * (lihat fonts/LICENSES.md). Kelas ini membaca manifest, menolak entri yang tidak aman/berlisensi lain,
 * dan menyinkronkan tabel `fonts` (idempoten) serta menyajikan path berkas font.
 */
class FontLibrary
{
    public const LICENSES = ['OFL-1.1', 'Apache-2.0', 'UFL-1.0'];

    public const ID_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /** @var array<string, mixed>|null */
    private ?array $manifest = null;

    public function __construct(private readonly ?string $directory = null) {}

    public function directory(): string
    {
        $dir = $this->directory ?? (string) config('menimpa.fonts_dir', 'fonts');

        return $this->isAbsolute($dir) ? $dir : base_path($dir);
    }

    /**
     * @return array<string, mixed>
     */
    public function manifest(): array
    {
        if ($this->manifest !== null) {
            return $this->manifest;
        }
        $path = $this->directory().DIRECTORY_SEPARATOR.'manifest.json';
        if (! is_file($path)) {
            throw new RuntimeException("Manifest font tidak ditemukan: {$path}");
        }
        $data = json_decode((string) file_get_contents($path), true);
        if (! is_array($data) || ! is_array($data['fonts'] ?? null)) {
            throw new RuntimeException('Manifest font tidak valid (JSON rusak atau tanpa daftar fonts).');
        }

        return $this->manifest = $data;
    }

    /**
     * Padanan font populer → id font yang aktif, urut seperti manifest.
     *
     * @param  list<string>|null  $enabledIds  null = tanpa saringan
     * @return array<string, list<string>>
     */
    public function aliases(?array $enabledIds = null): array
    {
        $out = [];
        $raw = $this->manifest()['aliases'] ?? [];
        foreach (is_array($raw) ? $raw : [] as $name => $ids) {
            $ids = array_values(array_filter(
                is_array($ids) ? $ids : [],
                fn ($id) => is_string($id) && ($enabledIds === null || in_array($id, $enabledIds, true)),
            ));
            if ($ids !== []) {
                $out[(string) $name] = $ids;
            }
        }

        return $out;
    }

    /**
     * Masalah satu entri manifest (kosong = boleh dipakai).
     *
     * @param  array<string, mixed>  $entry
     * @return list<string>
     */
    public function problems(array $entry): array
    {
        $id = is_string($entry['id'] ?? null) ? $entry['id'] : '';
        $problems = [];
        if ($id === '' || strlen($id) > 80 || ! preg_match(self::ID_PATTERN, $id)) {
            $problems[] = 'id tidak valid';
        }
        if (! in_array($entry['license'] ?? null, self::LICENSES, true)) {
            $problems[] = 'lisensi di luar daftar izin';
        }
        if (FontCategory::tryFrom((string) ($entry['category'] ?? '')) === null) {
            $problems[] = 'kategori tidak dikenal';
        }
        foreach (['family', 'style'] as $key) {
            if (! is_string($entry[$key] ?? null) || trim($entry[$key]) === '') {
                $problems[] = "{$key} kosong";
            }
        }
        $weight = $entry['weight'] ?? null;
        if (! is_int($weight) || $weight < 1 || $weight > 1000) {
            $problems[] = 'weight tidak valid';
        }
        $file = is_string($entry['file'] ?? null) ? $entry['file'] : '';
        if (! preg_match('#^files/[a-z0-9-]+/[a-z0-9-]+\.(ttf|otf)$#', $file)) {
            $problems[] = 'path berkas tidak valid';
        } elseif (! is_file($this->directory().DIRECTORY_SEPARATOR.$file)) {
            $problems[] = 'berkas font tidak ada';
        }
        $license = is_string($entry['license_file'] ?? null) ? $entry['license_file'] : '';
        if (! preg_match('#^licenses/[a-z0-9-]+/[A-Za-z]+\.txt$#', $license)
            || ! is_file($this->directory().DIRECTORY_SEPARATOR.$license)) {
            $problems[] = 'berkas lisensi tidak ada';
        }

        return $problems;
    }

    /**
     * Samakan tabel `fonts` dengan manifest. Entri bermasalah dilewati (dilaporkan), font yang hilang dari
     * manifest dihapus. `enabled` & `features` dipertahankan; `features` direset bila berkas berubah.
     *
     * @return array{added: int, updated: int, unchanged: int, removed: int, skipped: array<string, list<string>>}
     */
    public function sync(bool $dryRun = false): array
    {
        $summary = ['added' => 0, 'updated' => 0, 'unchanged' => 0, 'removed' => 0, 'skipped' => []];
        $rows = [];
        foreach ($this->manifest()['fonts'] as $i => $entry) {
            if (! is_array($entry)) {
                $summary['skipped']["#{$i}"] = ['entri bukan objek'];

                continue;
            }
            $problems = $this->problems($entry);
            $id = is_string($entry['id'] ?? null) ? $entry['id'] : "#{$i}";
            if ($problems !== [] || isset($rows[$id])) {
                $summary['skipped'][$id] = $problems ?: ['id ganda'];

                continue;
            }
            $rows[$id] = $this->row($entry);
        }

        DB::transaction(function () use ($rows, $dryRun, &$summary) {
            $existing = Font::query()->get()->keyBy('id');
            foreach ($rows as $id => $row) {
                /** @var Font|null $font */
                $font = $existing->get($id);
                if ($font === null) {
                    $summary['added']++;
                    if (! $dryRun) {
                        Font::query()->create(['id' => $id] + $row + ['enabled' => true, 'features' => null]);
                    }

                    continue;
                }
                $font->fill($row);
                if ($font->isDirty('sha256')) {
                    $font->features = null;
                }
                if (! $font->isDirty()) {
                    $summary['unchanged']++;

                    continue;
                }
                $summary['updated']++;
                if (! $dryRun) {
                    $font->save();
                }
            }
            $stale = $existing->keys()->diff(array_keys($rows));
            $summary['removed'] = $stale->count();
            if (! $dryRun && $stale->isNotEmpty()) {
                Font::query()->whereIn('id', $stale->all())->delete();
            }
        });

        return $summary;
    }

    /**
     * Data font untuk klien (pemilih font, FontFace). `url` memuat versi berkas (`v`) agar aman di-cache lama.
     *
     * @return array<string, mixed>
     */
    public function payload(Font $font): array
    {
        return [
            'id' => $font->id,
            'family' => $font->family,
            'style' => $font->style,
            'weight' => $font->weight,
            'italic' => $font->italic,
            'axes' => $font->axes,
            'category' => $font->category->value,
            'latin_ext' => $font->latin_ext,
            'license' => $font->license,
            'version' => $font->version,
            'designer' => $font->designer,
            'source_url' => $font->source_url,
            'alias_of' => $font->alias_of ?? [],
            'url' => route('api.fonts.file', ['font' => $font->id, 'v' => $this->fileVersion($font)]),
        ];
    }

    public function fileVersion(Font $font): string
    {
        return substr($font->sha256, 0, 12);
    }

    /**
     * Path absolut berkas font yang dijamin berada di dalam folder pustaka.
     */
    public function path(Font $font): ?string
    {
        $base = realpath($this->directory());
        $path = realpath($this->directory().DIRECTORY_SEPARATOR.$font->file);
        if ($base === false || $path === false || ! is_file($path)) {
            return null;
        }

        return str_starts_with($path, $base.DIRECTORY_SEPARATOR) ? $path : null;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private function row(array $entry): array
    {
        $axes = null;
        if (is_array($entry['axes'] ?? null)) {
            foreach ($entry['axes'] as $tag => $range) {
                if (is_string($tag) && preg_match('/^[a-zA-Z]{4}$/', $tag) && is_array($range) && count($range) === 2) {
                    $axes[$tag] = [(float) $range[0], (float) $range[1]];
                }
            }
        }
        $aliases = array_values(array_filter((array) ($entry['alias_of'] ?? []), 'is_string'));

        return [
            'family' => mb_substr((string) $entry['family'], 0, 120),
            'style' => mb_substr((string) $entry['style'], 0, 40),
            'weight' => (int) $entry['weight'],
            'italic' => (bool) ($entry['italic'] ?? false),
            'axes' => $axes,
            'latin_ext' => (bool) ($entry['latin_ext'] ?? true),
            'category' => FontCategory::from((string) $entry['category']),
            'file' => (string) $entry['file'],
            'sha256' => is_string($entry['sha256'] ?? null) && preg_match('/^[a-f0-9]{64}$/', $entry['sha256'])
                ? $entry['sha256'] : '',
            'license' => (string) $entry['license'],
            'version' => is_string($entry['version'] ?? null) ? mb_substr($entry['version'], 0, 60) : null,
            'designer' => is_string($entry['designer'] ?? null) ? mb_substr($entry['designer'], 0, 255) : null,
            'source_url' => mb_substr((string) ($entry['source_url'] ?? ''), 0, 255),
            'alias_of' => $aliases === [] ? null : $aliases,
        ];
    }

    private function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }
}
