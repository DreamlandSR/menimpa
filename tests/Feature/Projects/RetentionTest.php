<?php

use App\Enums\AssetKind;
use App\Models\Project;
use App\Models\ProjectRevision;
use App\Services\Projects\ProjectPruner;
use App\Services\Storage\ProjectStorage;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    acceptTerms();
    Storage::fake('local');
    config(['menimpa.retention_hours' => 24]);
    $this->freezeSecond();
});

/**
 * Proyek dengan satu berkas asli dan satu revisi, aktivitas terakhir $hoursAgo jam lalu.
 */
function projectWithFiles(float $hoursAgo, bool $saved = false): Project
{
    $last = now()->subMinutes((int) round($hoursAgo * 60));
    $project = Project::factory()->create([
        'width' => 4,
        'height' => 3,
        'last_activity_at' => $last,
        'expires_at' => $saved ? null : $last->copy()->addHours(24),
        'saved_at' => $saved ? $last : null,
    ]);
    $asset = app(ProjectStorage::class)->store($project, AssetKind::Original, tinyPng(), 'png');
    $project->forceFill(['original_asset_id' => $asset->id])->save();
    $project->revisions()->create(['seq' => 1, 'action' => 'create', 'document' => ['schemaVersion' => 1]]);

    return $project;
}

function projectFiles(Project $project): array
{
    return Storage::disk('local')->allFiles(ProjectStorage::directoryFor($project));
}

// --- KPI K8 -------------------------------------------------------------------------------------

it('menghapus berkas & baris proyek berusia 25 jam, tetapi tidak proyek tersimpan atau yang masih aktif', function () {
    $old = projectWithFiles(25);
    $savedOld = projectWithFiles(25 * 7, saved: true);
    $recent = projectWithFiles(23);

    $this->artisan('menimpa:prune')
        ->expectsOutputToContain('Dihapus: 1 proyek kedaluwarsa, 0 folder yatim, 1 berkas')
        ->assertSuccessful();

    expect(Project::find($old->id))->toBeNull()
        ->and(ProjectRevision::where('project_id', $old->id)->count())->toBe(0)
        ->and(projectFiles($old))->toBe([])
        ->and(Project::find($savedOld->id))->not->toBeNull()
        ->and(projectFiles($savedOld))->toHaveCount(1)
        ->and(Project::find($recent->id))->not->toBeNull()
        ->and(projectFiles($recent))->toHaveCount(1);
});

it('--dry-run tidak menghapus apa pun tetapi melaporkan jumlah & ukuran', function () {
    $old = projectWithFiles(25);
    $bytes = strlen(tinyPng());

    $this->artisan('menimpa:prune --dry-run')
        ->expectsOutputToContain("Akan dihapus: 1 proyek kedaluwarsa, 0 folder yatim, 1 berkas ({$bytes} B)")
        ->expectsOutputToContain('tidak ada yang dihapus')
        ->assertSuccessful();

    expect(Project::find($old->id))->not->toBeNull()->and(projectFiles($old))->toHaveCount(1);
});

it('--all menghapus semua proyek yang tidak disimpan, tetap tidak menyentuh yang tersimpan', function () {
    $recent = projectWithFiles(1);
    $saved = projectWithFiles(1, saved: true);

    $this->artisan('menimpa:prune --all')->assertSuccessful();

    expect(Project::find($recent->id))->toBeNull()
        ->and(Project::find($saved->id))->not->toBeNull();
});

it('memakai MENIMPA_RETENTION_HOURS dari konfigurasi', function () {
    config(['menimpa.retention_hours' => 2]);
    $p = projectWithFiles(3);

    $this->artisan('menimpa:prune')->assertSuccessful();

    expect(Project::find($p->id))->toBeNull();
});

it('menghapus folder yatim yang sudah lama, tetapi tidak yang baru (unggahan mungkin sedang berjalan)', function () {
    $disk = Storage::disk('local');
    $disk->put('projects/01jz00000000000000000yatim/a.png', 'x');
    touch($disk->path('projects/01jz00000000000000000yatim/a.png'), now()->subHours(2)->getTimestamp());
    $disk->put('projects/01jz000000000000000000baru/a.png', 'y');

    $summary = app(ProjectPruner::class)->prune();

    expect($summary->orphanDirectories)->toBe(['projects/01jz00000000000000000yatim'])
        ->and($disk->exists('projects/01jz00000000000000000yatim'))->toBeFalse()
        ->and($disk->exists('projects/01jz000000000000000000baru/a.png'))->toBeTrue();
});

it('tidak menghapus proyek yang disimpan di antara pratinjau dan eksekusi', function () {
    $p = projectWithFiles(25);
    $pruner = app(ProjectPruner::class);
    expect($pruner->preview()->projectIds)->toBe([$p->id]);

    $p->forceFill(['saved_at' => now()])->save();

    expect($pruner->prune()->projectIds)->toBe([])->and(Project::find($p->id))->not->toBeNull();
});

it('menjadwalkan menimpa:prune tiap jam tanpa tumpang tindih', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($e) => str_contains($e->command ?? '', 'menimpa:prune'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue();
});

// --- aktivitas & kedaluwarsa ----------------------------------------------------------------------

it('memperpanjang masa simpan saat proyek dibuka atau diubah', function () {
    $p = projectWithFiles(10);

    $this->get("/proyek/{$p->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('project.expiresAt', now()->addHours(24)->toIso8601String())
            ->where('project.lastActivityAt', now()->toIso8601String()));

    $p->refresh();
    expect($p->last_activity_at->equalTo(now()))->toBeTrue()
        ->and($p->expires_at->equalTo(now()->addHours(24)))->toBeTrue();
});

it('memperlakukan proyek kedaluwarsa yang belum dibersihkan sebagai tidak ada', function () {
    $p = projectWithFiles(25);

    $this->get("/proyek/{$p->id}")->assertNotFound();
    $this->postJson("/api/v1/projects/{$p->id}/save", ['consent' => true])
        ->assertNotFound()->assertJsonPath('error.code', 'not_found');

    expect($p->refresh()->saved_at)->toBeNull();
});

// --- simpan proyek --------------------------------------------------------------------------------

it('menyimpan proyek hanya dengan persetujuan eksplisit', function () {
    $p = projectWithFiles(1);

    $this->postJson("/api/v1/projects/{$p->id}/save", ['consent' => false])
        ->assertUnprocessable()
        ->assertJsonPath('error.message', 'Centang persetujuan untuk menyimpan proyek.');
    $this->postJson("/api/v1/projects/{$p->id}/save", [])->assertUnprocessable();
    expect($p->refresh()->saved_at)->toBeNull();

    $this->postJson("/api/v1/projects/{$p->id}/save", ['consent' => true])
        ->assertOk()
        ->assertExactJson(['saved_at' => now()->toIso8601String(), 'expires_at' => null]);

    $p->refresh();
    expect($p->saved_at)->not->toBeNull()->and($p->expires_at)->toBeNull();

    // Tersimpan: tidak ikut retensi walau tidak disentuh berhari-hari.
    $this->travel(30)->days();
    $this->artisan('menimpa:prune')->assertSuccessful();
    expect(Project::find($p->id))->not->toBeNull();
});

it('membatalkan simpan: kembali ikut retensi dihitung dari sekarang', function () {
    $p = projectWithFiles(100, saved: true);

    $this->deleteJson("/api/v1/projects/{$p->id}/save")
        ->assertOk()
        ->assertExactJson(['saved_at' => null, 'expires_at' => now()->addHours(24)->toIso8601String()]);

    expect($p->refresh()->saved_at)->toBeNull();
});

// --- hapus proyek ---------------------------------------------------------------------------------

it('menghapus proyek beserta semua berkas dan barisnya', function () {
    $p = projectWithFiles(1, saved: true);

    $this->deleteJson("/api/v1/projects/{$p->id}")->assertNoContent();

    expect(Project::find($p->id))->toBeNull()
        ->and(ProjectRevision::where('project_id', $p->id)->count())->toBe(0)
        ->and(projectFiles($p))->toBe([]);
    $this->deleteJson("/api/v1/projects/{$p->id}")->assertNotFound();
});

// --- beranda & pengaturan -------------------------------------------------------------------------

it('menampilkan sesi aktif dan proyek tersimpan di beranda, tanpa yang kedaluwarsa', function () {
    $active = projectWithFiles(2);
    $saved = projectWithFiles(50, saved: true);
    projectWithFiles(25);

    $this->get('/')->assertInertia(fn (Assert $page) => $page
        ->has('projects.active', 1)
        ->where('projects.active.0.id', $active->id)
        ->where('projects.active.0.expiresAt', $active->expires_at->toIso8601String())
        ->where('projects.active.0.originalUrl', "/api/v1/assets/{$active->original_asset_id}")
        ->has('projects.saved', 1)
        ->where('projects.saved.0.id', $saved->id)
        ->where('projects.saved.0.expiresAt', null)
        ->where('strings.list.active_hint', 'Dihapus otomatis 24 jam setelah aktivitas terakhir, kecuali disimpan.'));
});

it('pratinjau pembersihan tidak menghapus, eksekusi butuh konfirmasi', function () {
    $old = projectWithFiles(25);
    projectWithFiles(1);
    $bytes = strlen(tinyPng());

    $this->getJson('/api/v1/maintenance/prune-preview')
        ->assertOk()
        ->assertExactJson(['projects' => 1, 'orphan_directories' => 0, 'files' => 1, 'bytes' => $bytes]);
    expect(Project::find($old->id))->not->toBeNull();

    $this->postJson('/api/v1/maintenance/prune', [])
        ->assertUnprocessable()
        ->assertJsonPath('error.message', 'Konfirmasi diperlukan untuk menghapus file.');
    expect(Project::find($old->id))->not->toBeNull();

    $this->postJson('/api/v1/maintenance/prune', ['confirm' => true])
        ->assertOk()
        ->assertExactJson(['projects' => 1, 'orphan_directories' => 0, 'files' => 1, 'bytes' => $bytes]);
    expect(Project::find($old->id))->toBeNull()->and(Project::count())->toBe(1);
});

it('menampilkan halaman pengaturan dengan retensi dari konfigurasi', function () {
    $this->get('/pengaturan')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Settings')
        ->where('retentionHours', 24)
        ->where('strings.retention.body', fn (string $t) => str_contains($t, '24 jam')));
});
