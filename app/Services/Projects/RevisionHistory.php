<?php

namespace App\Services\Projects;

use App\Domain\Document\DefaultDocument;
use App\Domain\Document\DocumentValidator;
use App\Models\Project;
use App\Models\ProjectRevision;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Riwayat dokumen editor (ARSITEKTUR §5 `project_revisions`, PRD US-13).
 *
 * - Setiap aksi = revisi baru `seq` = aktif + 1; revisi di atas `current_revision` (cabang redo) dibuang dulu.
 * - Undo/redo hanya memindahkan `current_revision` ke revisi tetangga yang masih ada.
 * - Maks. `menimpa.history.max_revisions` revisi per proyek; yang tertua dipangkas (≥ 50 langkah tetap ada).
 * - `base_seq` = revisi yang dilihat klien; bila bukan revisi aktif (tab lain sudah mengubah) → RevisionConflict.
 *
 * Semua operasi mengunci baris proyek (SELECT … FOR UPDATE) agar dua permintaan bersamaan tidak membuat
 * dua revisi dengan seq yang sama.
 */
final class RevisionHistory
{
    public function __construct(private readonly DocumentValidator $validator) {}

    public static function maxRevisions(): int
    {
        return max(50, (int) config('menimpa.history.max_revisions', 200));
    }

    /**
     * Simpan dokumen sebagai revisi baru.
     *
     * @param  array<string, mixed>  $document
     *
     * @throws RevisionConflict
     * @throws ValidationException
     */
    public function commit(Project $project, int $baseSeq, string $action, array $document): HistoryState
    {
        return DB::transaction(function () use ($project, $baseSeq, $action, $document) {
            $locked = $this->lock($project);
            $this->guardBase($locked, $baseSeq);

            return $this->append($locked, $action, $document, $this->current($locked)?->document);
        });
    }

    /**
     * Ubah dokumen revisi aktif secara atomik (dipakai run di antrean, bukan editor): `$mutate` menerima
     * dokumen terkini di bawah kunci baris proyek dan mengembalikan dokumen baru, atau null bila tidak ada
     * yang perlu disimpan (mis. area sudah diubah pengguna). Tidak butuh baseSeq karena tidak ada jeda baca-tulis.
     *
     * @param  callable(array<string, mixed>): (array<string, mixed>|null)  $mutate
     *
     * @throws ValidationException
     */
    public function apply(Project $project, string $action, callable $mutate): ?HistoryState
    {
        return DB::transaction(function () use ($project, $action, $mutate) {
            $locked = $this->lock($project);
            $current = $this->current($locked)?->document;
            $document = $mutate($current ?? DefaultDocument::forImageHeight($locked->height));
            if ($document === null) {
                return null;
            }

            return $this->append($locked, $action, $document, $current);
        });
    }

    /**
     * Nonaktifkan label "Editan / Parodi" hanya lewat endpoint konfirmasi eksplisit (T-26).
     *
     * @throws RevisionConflict
     */
    public function disableLabel(Project $project, ?int $baseSeq = null): HistoryState
    {
        return DB::transaction(function () use ($project, $baseSeq) {
            $locked = $this->lock($project);
            if ($baseSeq !== null) {
                $this->guardBase($locked, $baseSeq);
            }
            $previous = $this->current($locked)?->document;
            $document = $previous ?? DefaultDocument::forImageHeight($locked->height);
            $label = is_array($document['label'] ?? null) ? $document['label'] : [];
            $label['enabled'] = false;
            $document['label'] = $label;

            return $this->append($locked, 'label.disable', $document, $previous, allowLabelDisable: true);
        });
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>|null  $previous
     */
    private function append(Project $locked, string $action, array $document, ?array $previous, bool $allowLabelDisable = false): HistoryState
    {
        $document = $this->validator->validate($document, $locked, $previous, $allowLabelDisable);

        // Aksi baru setelah undo: cabang redo tidak bisa dicapai lagi.
        $locked->revisions()->where('seq', '>', $locked->current_revision)->delete();

        $seq = $locked->current_revision + 1;
        $locked->revisions()->create(['seq' => $seq, 'action' => $action, 'document' => $document]);
        $locked->forceFill(['current_revision' => $seq])->save();

        $locked->revisions()->where('seq', '<=', $seq - self::maxRevisions())->delete();

        return $this->stateOf($locked);
    }

    /**
     * @throws RevisionConflict
     */
    public function undo(Project $project, ?int $baseSeq = null): HistoryState
    {
        return $this->move($project, $baseSeq, 'undo');
    }

    /**
     * @throws RevisionConflict
     */
    public function redo(Project $project, ?int $baseSeq = null): HistoryState
    {
        return $this->move($project, $baseSeq, 'redo');
    }

    /** Keadaan riwayat saat ini (untuk props editor & GET /projects/{p}). */
    public function state(Project $project): HistoryState
    {
        return $this->stateOf($project);
    }

    /**
     * @throws RevisionConflict
     */
    private function move(Project $project, ?int $baseSeq, string $direction): HistoryState
    {
        return DB::transaction(function () use ($project, $baseSeq, $direction) {
            $locked = $this->lock($project);
            if ($baseSeq !== null) {
                $this->guardBase($locked, $baseSeq);
            }

            $target = $direction === 'undo'
                ? $locked->revisions()->where('seq', '<', $locked->current_revision)->max('seq')
                : $locked->revisions()->where('seq', '>', $locked->current_revision)->min('seq');

            if ($target === null) {
                throw new RevisionConflict($direction === 'undo' ? 'nothing_to_undo' : 'nothing_to_redo', $this->stateOf($locked));
            }

            $locked->forceFill(['current_revision' => (int) $target])->save();

            return $this->stateOf($locked);
        });
    }

    private function lock(Project $project): Project
    {
        /** @var Project */
        return Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * @throws RevisionConflict
     */
    private function guardBase(Project $project, int $baseSeq): void
    {
        if ($baseSeq !== $project->current_revision) {
            throw new RevisionConflict('revision_conflict', $this->stateOf($project));
        }
    }

    private function current(Project $project): ?ProjectRevision
    {
        return $project->revisions()->where('seq', $project->current_revision)->first();
    }

    private function stateOf(Project $project): HistoryState
    {
        $current = $this->current($project);
        $before = $project->revisions()->where('seq', '<', $project->current_revision)->orderByDesc('seq')->first(['seq', 'action']);
        $after = $project->revisions()->where('seq', '>', $project->current_revision)->orderBy('seq')->first(['seq', 'action']);

        return new HistoryState(
            seq: $project->current_revision,
            document: $current === null ? [] : $current->document,
            action: $current?->action,
            // Undo membatalkan aksi revisi AKTIF (kembali ke revisi sebelumnya); redo mengulang aksi revisi berikutnya.
            undoAction: $before !== null ? $current?->action : null,
            redoAction: $after?->action,
            undoSteps: $project->revisions()->where('seq', '<', $project->current_revision)->count(),
            redoSteps: $project->revisions()->where('seq', '>', $project->current_revision)->count(),
        );
    }
}
