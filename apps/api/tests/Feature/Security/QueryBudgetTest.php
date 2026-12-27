<?php

declare(strict_types=1);

use Database\Seeders\DemoContentSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(fn () => $this->seed(DemoContentSeeder::class));

// Query budgets for the public endpoints that every visitor and every search crawler hits. The seeded catalogue has dozens of plans and prices,
// so a lazy-loading loop (N+1) would blow these budgets immediately. Measured on the dev database: site 3, categories 7, plans 7, tlds 2.
it('keeps public catalogue endpoints inside their query budget', function (string $path, int $budget) {
    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });
    test()->getJson('/api/v1/public/'.$path)->assertOk();
    fwrite(STDERR, sprintf("\n[query-budget] %-34s %d queries (budget %d)", $path, $queries, $budget));
    expect($queries)->toBeLessThanOrEqual($budget);
})->with([
    ['site', 6],
    ['categories', 12],
    ['categories/shared-hosting/plans', 12],
    ['categories/vps/plans', 12],
    ['tlds', 5],
    ['locations', 6],
    ['faqs', 4],
    ['status', 6],
    ['posts', 6],
]);
