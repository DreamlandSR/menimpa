<?php

use App\Models\Project;
use App\Policies\ProjectPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route as RouteFacade;

uses(RefreshDatabase::class);

it('mendaftarkan ProjectPolicy untuk model Project', function () {
    expect(Gate::getPolicyFor(Project::class))->toBeInstanceOf(ProjectPolicy::class);
});

it('mengizinkan semua aksi proyek untuk pengguna lokal tanpa login (MVP)', function (string $ability) {
    $project = Project::factory()->create();

    expect(Gate::allows($ability, $project))->toBeTrue();
})->with(['view', 'update', 'delete', 'export']);

it('memasang otorisasi ProjectPolicy di setiap route yang memuat {project}', function () {
    $unguarded = collect(RouteFacade::getRoutes()->getRoutes())
        ->filter(fn (Route $route) => in_array('project', $route->parameterNames(), true))
        ->reject(fn (Route $route) => collect($route->gatherMiddleware())
            ->contains(fn ($m) => is_string($m) && preg_match('/^can:[a-z]+,project$/', $m) === 1))
        ->map(fn (Route $route) => $route->methods()[0].' '.$route->uri())
        ->values()
        ->all();

    expect($unguarded)->toBe([]);
});

it('memasang pemeriksa retensi (project.activity) di setiap route yang memuat {project}', function () {
    $missing = collect(RouteFacade::getRoutes()->getRoutes())
        ->filter(fn (Route $route) => in_array('project', $route->parameterNames(), true))
        ->reject(fn (Route $route) => in_array('project.activity', $route->gatherMiddleware(), true))
        ->map(fn (Route $route) => $route->methods()[0].' '.$route->uri())
        ->values()
        ->all();

    expect($missing)->toBe([]);
});
