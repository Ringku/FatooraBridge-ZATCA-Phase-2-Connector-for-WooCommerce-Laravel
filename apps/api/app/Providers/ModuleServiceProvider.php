<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

/**
 * Registers per-module resources. Each bounded context under app/Modules owns
 * its migrations (docs/architecture/02-module-architecture.md).
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $migrationPaths = glob(app_path('Modules/*/Database/Migrations'), GLOB_ONLYDIR) ?: [];

        $this->loadMigrationsFrom($migrationPaths);
    }
}
