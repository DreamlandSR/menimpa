<?php

namespace App\Services\Projects;

use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Aturan retensi (PRD US-18): proyek yang tidak disimpan kedaluwarsa `retention_hours` jam setelah aktivitas
 * terakhir. Sumber kebenaran = `last_activity_at` + konfigurasi saat ini; `expires_at` hanya turunan untuk
 * tampilan dan selalu ditulis ulang setiap kali proyek disentuh.
 */
final class Retention
{
    public function hours(): int
    {
        return max(1, (int) config('menimpa.retention_hours'));
    }

    public function cutoff(): Carbon
    {
        return now()->subHours($this->hours());
    }

    public function isExpired(Project $project): bool
    {
        return ! $project->isSaved() && $project->last_activity_at->lessThanOrEqualTo($this->cutoff());
    }

    /** Catat aktivitas: perpanjang masa simpan proyek yang tidak disimpan. */
    public function touch(Project $project): void
    {
        $now = now();
        $project->forceFill([
            'last_activity_at' => $now,
            'expires_at' => $project->isSaved() ? null : $now->copy()->addHours($this->hours()),
        ])->save();
    }

    /**
     * @param  Builder<Project>  $query
     * @return Builder<Project>
     */
    public function scopeExpired(Builder $query): Builder
    {
        return $query->whereNull('saved_at')->where('last_activity_at', '<=', $this->cutoff());
    }

    /**
     * Proyek yang masih bisa dibuka (tersimpan, atau belum kedaluwarsa), terbaru dulu.
     *
     * @return Builder<Project>
     */
    public function visible(): Builder
    {
        return Project::query()
            ->where(fn (Builder $q) => $q->whereNotNull('saved_at')->orWhere('last_activity_at', '>', $this->cutoff()))
            ->orderByDesc('last_activity_at');
    }
}
