<?php

declare(strict_types=1);

namespace App\Core\Providers;

use App\Core\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Loads the business modules listed in config/modules.php.
 *
 * Each module lives in app/Modules/<Name> and may contain:
 *   Database/Migrations/   loaded automatically (migrations run in global filename order)
 *   Database/Seeders/      referenced from database/seeders
 *   Routes/api_v1.php      mounted under /api/v1 with the `api` middleware group
 *   <Name>ServiceProvider  registered automatically when present (bindings, events, policies)
 */
class ModuleServiceProvider extends ServiceProvider
{
    /** @return list<string> */
    public static function modules(): array
    {
        return array_values(config('modules', []));
    }

    public static function path(string $module, string $suffix = ''): string
    {
        return app_path('Modules/'.$module.($suffix !== '' ? '/'.ltrim($suffix, '/') : ''));
    }

    public function register(): void
    {
        foreach (self::modules() as $module) {
            $provider = "App\\Modules\\{$module}\\{$module}ServiceProvider";
            if (class_exists($provider)) {
                $this->app->register($provider);
            }
        }
    }

    public function boot(): void
    {
        foreach (self::modules() as $module) {
            $migrations = self::path($module, 'Database/Migrations');
            if (is_dir($migrations)) {
                $this->loadMigrationsFrom($migrations);
            }
        }
    }

    /** Called from bootstrap/app.php withRouting(then: ...). */
    public static function registerApiRoutes(): void
    {
        $version = config('nelsis.api.version', 'v1');

        Route::middleware('api')->prefix('api/'.$version)->as('api.'.$version.'.')->group(function () use ($version) {
            Route::get('health', HealthController::class)->name('health');

            foreach (self::modules() as $module) {
                $file = self::path($module, "Routes/api_{$version}.php");
                if (is_file($file)) {
                    require $file;
                }
            }
        });
    }
}
