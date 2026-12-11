<?php

namespace App\Services\Projects;

use App\Models\Project;
use App\Services\Storage\ProjectStorage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Builder;

/**
 * Menghapus proyek kedaluwarsa (berkas + baris, termasuk region/revisi/run lewat cascade) dan folder
 * proyek yatim (berkas tanpa baris DB). Proyek tersimpan TIDAK PERNAH dihapus di sini.
 */
final class ProjectPruner
{
    /** Folder yatim baru dihapus bila berkas terbarunya lebih tua dari ini (unggahan bisa sedang berjalan). */
    public const ORPHAN_GRACE_MINUTES = 60;

    public function __construct(
        private readonly ProjectStorage $storage,
        private readonly Retention $retention,
    ) {}

    /**
     * @param  bool  $all  true: semua proyek yang tidak disimpan, kedaluwarsa atau belum
     */
    public function preview(bool $all = false): PruneSummary
    {
        $disk = $this->storage->disk();
        $ids = $this->candidates($all)->pluck('id')->map(fn ($id) => (string) $id)->values()->all();
        $orphans = $this->orphanDirectories($disk);

        [$files, $bytes] = [0, 0];
        foreach ([...array_map(fn (string $id) => "projects/{$id}", $ids), ...$orphans] as $dir) {
            foreach ($disk->allFiles($dir) as $file) {
                $files++;
                $bytes += $disk->size($file);
            }
        }

        return new PruneSummary($ids, $orphans, $files, $bytes);
    }

    public function prune(bool $all = false): PruneSummary
    {
        $plan = $this->preview($all);
        $deleted = [];

        foreach ($plan->projectIds as $id) {
            // Periksa ulang saat eksekusi: proyek bisa saja baru disimpan/disentuh setelah pratinjau.
            $project = $this->candidates($all)->whereKey($id)->first();
            if ($project === null) {
                continue;
            }
            $this->storage->deleteProjectFiles($project);
            $project->delete();
            $deleted[] = $id;
        }

        $disk = $this->storage->disk();
        $orphans = array_values(array_intersect($plan->orphanDirectories, $this->orphanDirectories($disk)));
        foreach ($orphans as $dir) {
            $disk->deleteDirectory($dir);
        }

        // Ringkasan memakai angka pratinjau, dikurangi proyek yang batal dihapus.
        $skipped = array_diff($plan->projectIds, $deleted);
        if ($skipped === [] && $orphans === $plan->orphanDirectories) {
            return $plan;
        }

        return new PruneSummary($deleted, $orphans, $plan->files, $plan->bytes);
    }

    /**
     * @return Builder<Project>
     */
    private function candidates(bool $all)
    {
        return $all
            ? Project::query()->whereNull('saved_at')
            : $this->retention->scopeExpired(Project::query());
    }

    /**
     * @return list<string>
     */
    private function orphanDirectories(Filesystem $disk): array
    {
        $dirs = $disk->directories('projects');
        if ($dirs === []) {
            return [];
        }

        $known = Project::query()->pluck('id')->map(fn ($id) => strtolower((string) $id))->flip();
        $graceStart = now()->subMinutes(self::ORPHAN_GRACE_MINUTES)->getTimestamp();
        $orphans = [];

        foreach ($dirs as $dir) {
            if ($known->has(strtolower(basename($dir)))) {
                continue;
            }
            $files = $disk->allFiles($dir);
            $newest = $files === [] ? 0 : max(array_map(fn (string $f) => $disk->lastModified($f), $files));
            if ($newest <= $graceStart) {
                $orphans[] = $dir;
            }
        }

        return $orphans;
    }
}
