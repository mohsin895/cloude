<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
 * Rollback strategy check: every migration must be reversible. Migrates from empty, rolls everything
 * back, verifies the schema is empty again (no orphan tables, functions or triggers), then re-migrates.
 * Run separately: `php artisan test --testsuite=Migrations`.
 */
it('rolls back every migration cleanly and re-applies them', function () {
    $tables = fn () => collect(DB::select("select tablename from pg_tables where schemaname = 'public'"))->pluck('tablename')
        ->reject(fn ($t) => $t === 'migrations')->values();
    $functions = fn () => collect(DB::select("select proname from pg_proc p join pg_namespace n on n.oid = p.pronamespace where n.nspname = 'public' and proname like 'nelsis_%'"))->pluck('proname');

    Artisan::call('migrate:fresh', ['--force' => true]);
    $count = $tables()->count();
    expect($count)->toBeGreaterThan(100);

    Artisan::call('migrate:reset', ['--force' => true]);
    expect($tables()->all())->toBe([])->and($functions()->all())->toBe([]);

    Artisan::call('migrate', ['--force' => true]);
    expect($tables()->count())->toBe($count);

    // Step-by-step rollback of the last migration also works.
    Artisan::call('migrate:rollback', ['--step' => 1, '--force' => true]);
    Artisan::call('migrate', ['--force' => true]);
    expect($tables()->count())->toBe($count);

    RefreshDatabaseState::$migrated = false; // force a fresh, seeded database for any later test
});
