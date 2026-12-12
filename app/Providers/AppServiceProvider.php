<?php

namespace App\Providers;

use App\Models\Project;
use App\Policies\ProjectPolicy;
use App\Runs\RunRegistry;
use App\Services\Storage\ProjectStorage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ProjectStorage::class);
        $this->app->singleton(RunRegistry::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Didaftarkan eksplisit (bukan hanya auto-discovery) agar titik otorisasi proyek jelas.
        Gate::policy(Project::class, ProjectPolicy::class);

        // Saat pengembangan/test: tangkap lazy loading N+1 dan atribut yang tidak ada.
        Model::shouldBeStrict(! $this->app->isProduction());
    }
}
