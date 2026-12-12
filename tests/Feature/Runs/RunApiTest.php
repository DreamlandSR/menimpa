<?php

use App\Enums\RunStatus;
use App\Enums\RunType;
use App\Jobs\ProcessRun;
use App\Models\ProcessingRun;
use App\Models\Project;
use App\Runs\RunRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ScriptedRunHandler;

uses(RefreshDatabase::class);

beforeEach(function () {
    acceptTerms();
    ScriptedRunHandler::reset();
    app(RunRegistry::class)->register(RunType::Detect, ScriptedRunHandler::class);
    app(RunRegistry::class)->register(RunType::Refine, ScriptedRunHandler::class, 'refine');
    config(['menimpa.retention_hours' => 24]);
});

function json(string $method, string $uri, array $data = [])
{
    return test()->json($method, $uri, $data);
}

it('membuat run (202), menyimpan params, dan men-dispatch job ke antrean jenisnya', function () {
    Queue::fake();
    $project = Project::factory()->create();

    $response = json('POST', "/api/v1/projects/{$project->id}/runs", ['type' => 'detect', 'params' => ['size' => 5]]);

    $response->assertStatus(202)
        ->assertJsonPath('run.type', 'detect')
        ->assertJsonPath('run.status', 'queued')
        ->assertJsonPath('run.progress', 0)
        ->assertJsonPath('run.result', null)
        ->assertJsonPath('run.error', null)
        ->assertJsonMissingPath('run.params');
    $run = ProcessingRun::sole();
    expect($run->params)->toBe(['size' => 5])->and($run->project_id)->toBe($project->id);
    Queue::assertPushedOn('default', ProcessRun::class, fn (ProcessRun $job) => $job->runId === $run->id);

    json('POST', "/api/v1/projects/{$project->id}/runs", ['type' => 'refine'])->assertStatus(202);
    Queue::assertPushedOn('refine', ProcessRun::class);
});

it('menolak jenis run tanpa handler dengan 422 run_type_unsupported', function () {
    Queue::fake();
    $project = Project::factory()->create();

    json('POST', "/api/v1/projects/{$project->id}/runs", ['type' => 'export'])
        ->assertStatus(422)
        ->assertExactJson(['error' => ['code' => 'run_type_unsupported', 'message' => 'Proses ini belum tersedia di versi ini.']]);

    expect(ProcessingRun::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('memvalidasi jenis & params (aturan handler, ukuran maksimum)', function (array $body) {
    Queue::fake();
    $project = Project::factory()->create();

    json('POST', "/api/v1/projects/{$project->id}/runs", $body)
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed');
    expect(ProcessingRun::count())->toBe(0);
})->with([
    'tanpa jenis' => [[]],
    'jenis asing' => [['type' => 'hapus_semua']],
    'params bukan objek' => [['type' => 'detect', 'params' => 'x']],
    'aturan handler' => [['type' => 'detect', 'params' => ['size' => 500]]],
    'params terlalu besar' => [['type' => 'detect', 'params' => ['pad' => str_repeat('a', 17 * 1024)]]],
]);

it('404 untuk proyek kedaluwarsa (buat, polling, batal)', function () {
    Queue::fake();
    $project = Project::factory()->create(['last_activity_at' => now()->subHours(25)]);
    $run = ProcessingRun::factory()->for($project)->create();

    json('POST', "/api/v1/projects/{$project->id}/runs", ['type' => 'detect'])->assertNotFound();
    json('GET', "/api/v1/runs/{$run->id}")->assertNotFound()->assertJsonPath('error.code', 'not_found');
    json('POST', "/api/v1/runs/{$run->id}/cancel")->assertNotFound();
    expect($run->fresh()->status)->toBe(RunStatus::Queued);
});

it('polling mengembalikan status, progres, hasil, galat & waktu tanpa memperpanjang masa simpan', function () {
    $this->freezeSecond();
    $project = Project::factory()->create(['last_activity_at' => now()->subHour()]);
    $done = ProcessingRun::factory()->for($project)->create([
        'status' => RunStatus::Done, 'progress' => 100, 'result' => ['regions' => 3],
        'timings' => ['total_ms' => 850], 'params' => ['rahasia' => 'tidak dikirim'],
    ]);
    $failed = ProcessingRun::factory()->for($project)->create([
        'status' => RunStatus::Failed, 'error_code' => 'vision_busy', 'error_message' => 'Pesan aman.', 'result' => ['x' => 1],
    ]);

    json('GET', "/api/v1/runs/{$done->id}")
        ->assertOk()
        ->assertJsonPath('run.status', 'done')
        ->assertJsonPath('run.progress', 100)
        ->assertJsonPath('run.result', ['regions' => 3])
        ->assertJsonPath('run.timings', ['total_ms' => 850])
        ->assertJsonMissingPath('run.params');
    json('GET', "/api/v1/runs/{$failed->id}")
        ->assertOk()
        ->assertJsonPath('run.result', null)
        ->assertJsonPath('run.error', ['code' => 'vision_busy', 'message' => 'Pesan aman.']);

    expect($project->fresh()->last_activity_at->equalTo(now()->subHour()))->toBeTrue();
    json('GET', '/api/v1/runs/01jzzzzzzzzzzzzzzzzzzzzzzz')->assertNotFound();
});

it('membatalkan run yang menunggu; run yang sudah berhenti tidak berubah (idempoten)', function () {
    $queued = ProcessingRun::factory()->create();
    $done = ProcessingRun::factory()->create(['status' => RunStatus::Done, 'progress' => 100]);

    json('POST', "/api/v1/runs/{$queued->id}/cancel")
        ->assertStatus(202)
        ->assertJsonPath('run.status', 'cancelled');
    expect($queued->fresh()->finished_at)->not->toBeNull();

    json('POST', "/api/v1/runs/{$done->id}/cancel")->assertStatus(202)->assertJsonPath('run.status', 'done');
    json('POST', "/api/v1/runs/{$queued->id}/cancel")->assertStatus(202)->assertJsonPath('run.status', 'cancelled');
});

it('run yang dibatalkan sebelum diambil worker tidak pernah dikerjakan', function () {
    $run = ProcessingRun::factory()->create(['status' => RunStatus::Cancelled]);

    (new ProcessRun($run->id))->handle(app(RunRegistry::class), app());

    expect(ScriptedRunHandler::$calls)->toBe(0)->and($run->fresh()->status)->toBe(RunStatus::Cancelled);
});

it('alur lengkap lewat antrean sync: POST → selesai → GET', function () {
    $project = Project::factory()->create();

    $id = json('POST', "/api/v1/projects/{$project->id}/runs", ['type' => 'detect', 'params' => ['size' => 2]])
        ->assertStatus(202)
        ->json('run.id');

    json('GET', "/api/v1/runs/{$id}")
        ->assertOk()
        ->assertJsonPath('run.status', 'done')
        ->assertJsonPath('run.progress', 100)
        ->assertJsonPath('run.result', ['echo' => ['size' => 2]]);
});
