<?php

use App\Enums\AssetKind;
use App\Enums\ProjectStatus;
use App\Enums\RegionGranularity;
use App\Enums\RunStatus;
use App\Enums\RunType;
use App\Models\AiUsage;
use App\Models\AppSetting;
use App\Models\Asset;
use App\Models\Font;
use App\Models\ProcessingRun;
use App\Models\Project;
use App\Models\ProjectRevision;
use App\Models\TextRegion;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('memakai ULID untuk proyek, asset, dan run', function () {
    $project = Project::factory()->create();
    $asset = Asset::factory()->for($project)->create();
    $run = ProcessingRun::factory()->for($project)->create();

    expect(Str::isUlid($project->id))->toBeTrue()
        ->and(Str::isUlid($asset->id))->toBeTrue()
        ->and(Str::isUlid($run->id))->toBeTrue();
});

it('meng-cast kolom enum ke enum PHP', function () {
    $project = Project::factory()->create();
    $run = ProcessingRun::factory()->for($project)->create(['type' => RunType::Refine, 'status' => RunStatus::Superseded]);

    expect($project->fresh()?->status)->toBe(ProjectStatus::Active)
        ->and($run->fresh()?->type)->toBe(RunType::Refine)
        ->and($run->fresh()?->status)->toBe(RunStatus::Superseded);
});

it('menghapus semua data turunan saat proyek dihapus, tetapi mempertahankan catatan pemakaian AI', function () {
    $project = Project::factory()->create();
    $asset = Asset::factory()->for($project)->kind(AssetKind::Original)->create();
    $project->update(['original_asset_id' => $asset->id]);
    $line = TextRegion::factory()->for($project)->create();
    TextRegion::factory()->for($project)->create(['granularity' => RegionGranularity::Word, 'parent_id' => $line->id]);
    ProjectRevision::factory()->for($project)->create();
    ProcessingRun::factory()->for($project)->create();
    $usage = AiUsage::factory()->for($project)->create();

    $other = Project::factory()->create();
    Asset::factory()->for($other)->create();

    $project->delete();

    expect(Asset::query()->where('project_id', $project->id)->count())->toBe(0)
        ->and(TextRegion::query()->where('project_id', $project->id)->count())->toBe(0)
        ->and(ProjectRevision::query()->where('project_id', $project->id)->count())->toBe(0)
        ->and(ProcessingRun::query()->where('project_id', $project->id)->count())->toBe(0)
        ->and($usage->fresh()?->project_id)->toBeNull()
        ->and(Asset::query()->where('project_id', $other->id)->count())->toBe(1);
});

it('menghapus area anak saat area induk dihapus', function () {
    $line = TextRegion::factory()->create();
    TextRegion::factory()->create([
        'project_id' => $line->project_id,
        'granularity' => RegionGranularity::Word,
        'parent_id' => $line->id,
    ]);

    $line->delete();

    expect(TextRegion::query()->where('project_id', $line->project_id)->count())->toBe(0);
});

it('menolak nomor revisi ganda dalam satu proyek', function () {
    $project = Project::factory()->create();
    ProjectRevision::factory()->for($project)->create(['seq' => 1]);

    ProjectRevision::factory()->for($project)->create(['seq' => 1]);
})->throws(QueryException::class);

it('mengizinkan nomor revisi yang sama di proyek berbeda', function () {
    ProjectRevision::factory()->create(['seq' => 1]);
    ProjectRevision::factory()->create(['seq' => 1]);

    expect(ProjectRevision::query()->count())->toBe(2);
});

it('menyimpan font dengan id slug dan pengaturan key/value', function () {
    $font = Font::factory()->create(['id' => 'anton-regular', 'alias_of' => ['Impact']]);
    AppSetting::put('terms.accepted_version', 1);
    AppSetting::put('terms.accepted_version', 2);

    expect(Font::query()->find('anton-regular')?->alias_of)->toBe(['Impact'])
        ->and($font->enabled)->toBeTrue()
        ->and(AppSetting::get('terms.accepted_version'))->toBe(2)
        ->and(AppSetting::get('tidak.ada', 'bawaan'))->toBe('bawaan');
});
