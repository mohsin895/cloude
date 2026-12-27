<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
 * Feature tests run against a real PostgreSQL database (nelsis_test, see phpunit.xml): triggers, CHECK
 * constraints, citext and timestamptz behave exactly as in production. Each test runs in a transaction.
 */
require_once __DIR__.'/Support/Ordering.php';
require_once __DIR__.'/Support/Billing.php';
require_once __DIR__.'/Support/FakePanel.php';
require_once __DIR__.'/Support/Hosting.php';
require_once __DIR__.'/Support/FakeCompute.php';
require_once __DIR__.'/Support/Compute.php';
require_once __DIR__.'/Support/FakeRegistrar.php';
require_once __DIR__.'/Support/FakeMail.php';
require_once __DIR__.'/Support/Gateways.php';
require_once __DIR__.'/Support/SupportHelpers.php';
require_once __DIR__.'/Support/RouteSurface.php';
require_once __DIR__.'/Support/Management.php';
require_once __DIR__.'/Support/AiHelpers.php';

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');
pest()->extend(TestCase::class)->in('Unit');
pest()->extend(TestCase::class)->in('Migrations');

function api(string $path): string
{
    return '/api/v1/'.ltrim($path, '/');
}
