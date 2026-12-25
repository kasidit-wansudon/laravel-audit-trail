<?php

namespace Audit;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AuditServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/audit.php', 'audit');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if (config('audit.routes.enabled')) {
            Route::prefix(config('audit.routes.prefix'))
                ->middleware(config('audit.routes.middleware'))
                ->group(__DIR__.'/../routes/api.php');
        }

        if ($this->app->runningInConsole()) {
            $this->commands([PurgeCommand::class]);
            $this->publishes([__DIR__.'/../config/audit.php' => config_path('audit.php')], 'audit-config');
        }
    }
}
