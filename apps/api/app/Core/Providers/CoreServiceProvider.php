<?php

declare(strict_types=1);

namespace App\Core\Providers;

use App\Core\Database\BlueprintMacros;
use App\Core\Support\Time\TimePresenter;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

/**
 * Cross-cutting infrastructure shared by every module: schema macros, time presentation, core migrations.
 */
class CoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(TimePresenter::class, fn () => new TimePresenter(
            (string) config('nelsis.display_timezone', 'UTC'),
        ));
    }

    public function boot(): void
    {
        BlueprintMacros::register();
        Date::use(CarbonImmutable::class); // timestamps are immutable value objects everywhere
        Relation::enforceMorphMap(require __DIR__.'/../Database/morph_map.php');
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');

        // Storage is UTC everywhere. The connection config sets it; this guards against a misconfigured server.
        if (config('app.timezone') !== 'UTC') {
            throw new \RuntimeException('app.timezone must be UTC; use APP_DISPLAY_TIMEZONE for presentation.');
        }

        // Flag slow queries in logs (does not log bindings, which may contain personal data).
        $threshold = (float) config('nelsis.slow_query_ms', 500);
        DB::listen(function ($query) use ($threshold) {
            if ($query->time >= $threshold) {
                Log::warning('slow_query', ['connection' => $query->connectionName, 'ms' => $query->time, 'sql' => $query->sql]);
            }
        });
    }
}
