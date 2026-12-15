<?php

use App\Domain\Document\DefaultDocument;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    acceptTerms();
});

it('menolak simpan dokumen biasa dengan label.enabled=false', function () {
    $project = Project::factory()->create(['height' => 400, 'current_revision' => 1]);
    $doc = DefaultDocument::forImageHeight(400);
    $project->revisions()->create(['seq' => 1, 'document' => $doc, 'action' => 'create']);

    $doc['label']['enabled'] = false;

    $this->postJson("/api/v1/projects/{$project->id}/revisions", [
        'base_seq' => 1,
        'action' => 'label.style',
        'document' => $doc,
    ])->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonStructure(['error' => ['fields' => ['label.enabled']]]);
});

it('menonaktifkan label lewat POST /label/disable per proyek dengan konfirmasi eksplisit', function () {
    $project = Project::factory()->create(['height' => 400, 'current_revision' => 1]);
    $other = Project::factory()->create(['height' => 400, 'current_revision' => 1]);
    $doc = DefaultDocument::forImageHeight(400);
    $project->revisions()->create(['seq' => 1, 'document' => $doc, 'action' => 'create']);
    $other->revisions()->create(['seq' => 1, 'document' => $doc, 'action' => 'create']);

    // Tanpa centang konfirmasi atau pernyataan ditolak.
    $this->postJson("/api/v1/projects/{$project->id}/label/disable", [
        'confirm' => false,
        'acknowledgement' => 'Saya mengerti.',
    ])->assertStatus(422);

    // Konfirmasi sah menonaktifkan label hanya pada proyek ini.
    $res = $this->postJson("/api/v1/projects/{$project->id}/label/disable", [
        'confirm' => true,
        'acknowledgement' => 'Saya mengerti dan tidak akan memakai gambar ini untuk menipu.',
        'base_seq' => 1,
    ]);
    $res->assertOk()
        ->assertJsonPath('history.seq', 2)
        ->assertJsonPath('history.action', 'label.disable')
        ->assertJsonPath('history.document.label.enabled', false);

    // Proyek lain tetap memiliki label aktif.
    $this->getJson("/api/v1/projects/{$other->id}")
        ->assertOk()
        ->assertJsonPath('history.document.label.enabled', true);

    // Simpan revisi biasa setelah dinonaktifkan tetap diizinkan dan dapat diaktifkan kembali.
    $disabledDoc = $res->json('history.document');
    $disabledDoc['label']['opacity'] = 0.5;
    $this->postJson("/api/v1/projects/{$project->id}/revisions", [
        'base_seq' => 2,
        'action' => 'label.style',
        'document' => $disabledDoc,
    ])->assertCreated()
        ->assertJsonPath('history.document.label.enabled', false);
});

it('mengembalikan 409 bila base_seq kedaluwarsa saat menonaktifkan label', function () {
    $project = Project::factory()->create(['height' => 400, 'current_revision' => 2]);
    $doc = DefaultDocument::forImageHeight(400);
    $project->revisions()->create(['seq' => 2, 'document' => $doc, 'action' => 'create']);

    $this->postJson("/api/v1/projects/{$project->id}/label/disable", [
        'confirm' => true,
        'acknowledgement' => 'Saya mengerti dan tidak akan memakai gambar ini untuk menipu.',
        'base_seq' => 1,
    ])->assertStatus(409)
        ->assertJsonPath('error.code', 'revision_conflict')
        ->assertJsonPath('history.seq', 2);
});
