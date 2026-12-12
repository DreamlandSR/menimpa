<?php

use App\Domain\Document\DefaultDocument;
use App\Models\Project;
use App\Models\ProjectRevision;
use App\Services\Projects\RevisionHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    acceptTerms();
    config(['menimpa.retention_hours' => 24]);
});

/** Proyek dengan revisi awal seq 1 (seperti setelah unggah). */
function editableProject(): Project
{
    $project = Project::factory()->create(['current_revision' => 1]);
    ProjectRevision::factory()->for($project)->create(['seq' => 1, 'action' => 'create']);

    return $project;
}

/** Dokumen valid dengan penanda: opasitas label (0,3–1) membedakan revisi. */
function doc(float $opacity): array
{
    $document = DefaultDocument::forImageHeight(1080);
    $document['label']['opacity'] = $opacity;

    return $document;
}

function commit(Project $project, int $base, float $opacity, string $action = 'label.move')
{
    return test()->postJson("/api/v1/projects/{$project->id}/revisions", [
        'base_seq' => $base, 'action' => $action, 'document' => doc($opacity),
    ]);
}

it('menyimpan revisi baru dari revisi aktif dan mengembalikan keadaan riwayat', function () {
    $project = editableProject();

    commit($project, 1, 0.5)
        ->assertCreated()
        ->assertJsonPath('history.seq', 2)
        ->assertJsonPath('history.action', 'label.move')
        ->assertJsonPath('history.document.label.opacity', 0.5)
        ->assertJsonPath('history.undo', ['available' => true, 'action' => 'label.move', 'steps' => 1])
        ->assertJsonPath('history.redo', ['available' => false, 'action' => null, 'steps' => 0]);

    expect($project->fresh()->current_revision)->toBe(2)
        ->and($project->revisions()->pluck('seq')->all())->toBe([1, 2]);
});

it('409 revision_conflict bila base_seq bukan revisi aktif, dengan keadaan terbaru', function () {
    $project = editableProject();
    commit($project, 1, 0.5)->assertCreated();

    commit($project, 1, 0.9) // tab lain masih melihat seq 1
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'revision_conflict')
        ->assertJsonPath('error.message', 'Proyek ini diubah di tab lain. Editor sudah memuat versi terbaru.')
        ->assertJsonPath('history.seq', 2)
        ->assertJsonPath('history.document.label.opacity', 0.5);

    expect($project->revisions()->count())->toBe(2);
});

it('undo & redo berpindah antar revisi; aksi baru setelah undo membuang cabang redo', function () {
    $project = editableProject();
    commit($project, 1, 0.4, 'a.satu');
    commit($project, 2, 0.5, 'a.dua');
    commit($project, 3, 0.6, 'a.tiga');

    $this->postJson("/api/v1/projects/{$project->id}/history/undo")
        ->assertOk()
        ->assertJsonPath('history.seq', 3)
        ->assertJsonPath('history.document.label.opacity', 0.5)
        ->assertJsonPath('history.undo.action', 'a.dua')
        ->assertJsonPath('history.redo', ['available' => true, 'action' => 'a.tiga', 'steps' => 1]);
    $this->postJson("/api/v1/projects/{$project->id}/history/undo", ['base_seq' => 3])->assertJsonPath('history.seq', 2);
    $this->postJson("/api/v1/projects/{$project->id}/history/redo", ['base_seq' => 2])
        ->assertOk()
        ->assertJsonPath('history.seq', 3)
        ->assertJsonPath('history.redo.steps', 1);

    // Aksi baru di seq 3: revisi 4 (a.tiga) tidak bisa di-redo lagi.
    commit($project, 3, 0.8, 'a.baru')
        ->assertCreated()
        ->assertJsonPath('history.seq', 4)
        ->assertJsonPath('history.redo.available', false);
    expect($project->revisions()->orderBy('seq')->pluck('action')->all())->toBe(['create', 'a.satu', 'a.dua', 'a.baru']);
});

it('tidak bisa undo melewati revisi pertama atau redo di ujung riwayat (409 + keadaan)', function () {
    $project = editableProject();

    $this->postJson("/api/v1/projects/{$project->id}/history/undo")
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'nothing_to_undo')
        ->assertJsonPath('history.seq', 1)
        ->assertJsonPath('history.undo.available', false);
    $this->postJson("/api/v1/projects/{$project->id}/history/redo")
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'nothing_to_redo');
});

it('undo/redo dengan base_seq usang ditolak sebagai konflik', function () {
    $project = editableProject();
    commit($project, 1, 0.5);

    $this->postJson("/api/v1/projects/{$project->id}/history/undo", ['base_seq' => 1])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'revision_conflict');
    expect($project->fresh()->current_revision)->toBe(2);
});

it('memangkas revisi tertua di atas 200, minimal 50 langkah tetap bisa di-undo', function () {
    $project = editableProject();
    $history = app(RevisionHistory::class);
    for ($seq = 1; $seq <= 205; $seq++) {
        $state = $history->commit($project, $seq, 'langkah', doc(0.5));
    }

    expect($state->seq)->toBe(206)
        ->and($project->revisions()->count())->toBe(200)
        ->and($project->revisions()->min('seq'))->toBe(7)
        ->and($state->undoSteps)->toBe(199)
        ->and(RevisionHistory::maxRevisions())->toBeGreaterThanOrEqual(50);

    for ($i = 0; $i < 199; $i++) {
        $state = $history->undo($project);
    }
    expect($state->seq)->toBe(7)->and($state->undoSteps)->toBe(0);
});

it('menolak dokumen tidak valid tanpa membuat revisi, termasuk mematikan label', function (array $override, string $field) {
    $project = editableProject();
    $document = array_replace_recursive(doc(0.5), $override);

    $this->postJson("/api/v1/projects/{$project->id}/revisions", ['base_seq' => 1, 'action' => 'x', 'document' => $document])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonValidationErrors([$field], 'error.fields');

    expect($project->revisions()->count())->toBe(1)->and($project->fresh()->current_revision)->toBe(1);
})->with([
    'label dimatikan lewat simpan biasa' => [['label' => ['enabled' => false]], 'label.enabled'],
    'opasitas label terlalu rendah' => [['label' => ['opacity' => 0.1]], 'label.opacity'],
    'kunci tak dikenal' => [['rahasia' => 1], 'document'],
]);

it('memvalidasi base_seq & kunci aksi', function (array $body) {
    $project = editableProject();

    $this->postJson("/api/v1/projects/{$project->id}/revisions", $body)->assertStatus(422);
})->with([
    'tanpa base_seq' => [['action' => 'x', 'document' => []]],
    'aksi berisi spasi' => [['base_seq' => 1, 'action' => 'Hapus teks', 'document' => ['a' => 1]]],
    'aksi terlalu panjang' => [['base_seq' => 1, 'action' => str_repeat('a', 61), 'document' => ['a' => 1]]],
    'tanpa dokumen' => [['base_seq' => 1, 'action' => 'x']],
]);

it('GET /projects/{p} memuat ringkasan proyek dan revisi aktif', function () {
    $project = editableProject();
    commit($project, 1, 0.5);

    $this->getJson("/api/v1/projects/{$project->id}")
        ->assertOk()
        ->assertJsonPath('project.id', $project->id)
        ->assertJsonPath('history.seq', 2)
        ->assertJsonPath('history.undo.available', true);
});

it('editor memuat riwayat sehingga undo/redo bertahan setelah muat ulang', function () {
    $project = editableProject();
    commit($project, 1, 0.5);
    $this->postJson("/api/v1/projects/{$project->id}/history/undo");

    $this->get("/proyek/{$project->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Editor')
            ->where('history.seq', 1)
            ->where('history.redo.available', true)
            ->where('history.redo.action', 'label.move')
            ->where('editorStrings.actions.create', 'Gambar diunggah')
            ->has('history.document.label'));
});

it('proyek kedaluwarsa: semua endpoint riwayat 404', function () {
    $project = editableProject();
    $project->forceFill(['last_activity_at' => now()->subHours(25)])->save();

    commit($project, 1, 0.5)->assertNotFound();
    $this->postJson("/api/v1/projects/{$project->id}/history/undo")->assertNotFound();
    $this->getJson("/api/v1/projects/{$project->id}")->assertNotFound();
});
