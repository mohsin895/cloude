<?php

declare(strict_types=1);

use App\Core\Exceptions\ApiException;
use App\Modules\Ai\Services\Analytics\AnomalyDetector;
use App\Modules\Ai\Services\Analytics\ChurnScorer;
use App\Modules\Ai\Services\Analytics\ResourceForecaster;
use App\Modules\Ai\Services\PromptManager;
use App\Modules\Subscriptions\Models\Subscription;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

function aiServer(): string
{
    Notification::fake();
    test()->seed(DemoContentSeeder::class);
    config(['nelsis.portal_url' => 'http://localhost:3000']);
    foreach (['auth', 'cart', 'checkout', 'payments'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }

    return compReadyServer('an-01')['server']->id;
}

/** @param callable(int $i, CarbonImmutable $at): array<string, mixed> $row */
function aiSamples(string $serverId, CarbonImmutable $from, CarbonImmutable $to, int $stepMinutes, callable $row): void
{
    $batch = [];
    $i = 0;
    for ($t = $from; $t->lt($to); $t = $t->addMinutes($stepMinutes), $i++) {
        $batch[] = ['id' => strtolower((string) Str::ulid()), 'server_id' => $serverId, 'sampled_at' => $t, 'interval_seconds' => $stepMinutes * 60, 'source' => 'agent'] + $row($i, $t);
        if (count($batch) >= 500) {
            DB::table('compute_usage_samples')->insert($batch);
            $batch = [];
        }
    }
    $batch && DB::table('compute_usage_samples')->insert($batch);
}

it('reports a sustained CPU spike against the server\'s own baseline and stays quiet on normal data', function () {
    $s = aiServer();
    $now = CarbonImmutable::now()->startOfMinute();
    aiSamples($s, $now->subDays(7), $now->subHours(6), 30, fn ($i) => ['cpu_pct' => 18 + ($i % 5), 'mem_used_mb' => 1500, 'mem_total_mb' => 4096, 'disk_used_gb' => 10]);
    aiSamples($s, $now->subHours(6), $now, 10, fn ($i) => ['cpu_pct' => 19 + ($i % 3), 'mem_used_mb' => 1500, 'mem_total_mb' => 4096, 'disk_used_gb' => 10]);
    $calm = app(AnomalyDetector::class)->forServer($s, 6, $now);
    expect($calm['status'])->toBe('normal')->and($calm['anomalies'])->toBe([]);

    DB::table('compute_usage_samples')->where('server_id', $s)->where('sampled_at', '>=', $now->subHours(2))->update(['cpu_pct' => 97]);
    $hot = app(AnomalyDetector::class)->forServer($s, 6, $now);
    expect($hot['status'])->toBe('anomalies')->and($hot['anomalies'][0]['metric'])->toBe('cpu_pct')->and($hot['anomalies'][0]['direction'])->toBe('high')->and($hot['anomalies'][0]['points'])->toBeGreaterThanOrEqual(3);
});

it('does not guess when there is too little data, and does not flag a single blip', function () {
    $s = aiServer();
    $now = CarbonImmutable::now()->startOfMinute();
    expect(app(AnomalyDetector::class)->forServer($s, 6, $now)['status'])->toBe('insufficient_data');
    aiSamples($s, $now->subDays(7), $now->subHours(6), 30, fn ($i) => ['cpu_pct' => 20 + ($i % 4), 'mem_used_mb' => 1000, 'mem_total_mb' => 4096, 'disk_used_gb' => 10]);
    aiSamples($s, $now->subHours(6), $now, 10, fn ($i) => ['cpu_pct' => $i === 10 ? 99 : 21, 'mem_used_mb' => 1000, 'mem_total_mb' => 4096, 'disk_used_gb' => 10]);
    expect(app(AnomalyDetector::class)->forServer($s, 6, $now)['anomalies'])->toBe([]);
});

it('forecasts disk exhaustion from a clear trend and gives the fit quality', function () {
    $s = aiServer();
    $disk = (float) DB::table('servers')->where('id', $s)->value('disk_gb'); // 90% limit = 0.9 * disk
    $now = CarbonImmutable::now()->startOfHour();
    $perDay = 1.0;
    $end = $disk * 0.9 - 7 * $perDay; // 7 days of headroom
    aiSamples($s, $now->subDays(6), $now, 60, fn ($i, $t) => ['cpu_pct' => 10, 'disk_used_gb' => round($end - $perDay * $now->diffInHours($t, false) * -1 / 24, 3)]);
    $f = app(ResourceForecaster::class)->forecast($s, 'disk', 30, $now);
    expect($f['status'])->toBe('ok')->and($f['r_squared'])->toBeGreaterThan(0.99)->and($f['slope_per_day'])->toEqualWithDelta($perDay, 0.05)->and($f['days_to_limit'])->toEqualWithDelta(7.0, 0.7)->and($f['confidence'])->toBeIn(['medium', 'high']);
});

it('refuses to forecast flat or noisy data and short histories', function () {
    $s = aiServer();
    $now = CarbonImmutable::now()->startOfHour();
    aiSamples($s, $now->subDays(1), $now, 60, fn ($i) => ['cpu_pct' => 10, 'disk_used_gb' => 5 + $i * 0.1]);
    expect(app(ResourceForecaster::class)->forecast($s, 'disk', 30, $now)['status'])->toBe('insufficient_data');
    DB::table('compute_usage_samples')->where('server_id', $s)->delete();
    mt_srand(7);
    aiSamples($s, $now->subDays(6), $now, 60, fn ($i) => ['cpu_pct' => 10, 'disk_used_gb' => 20 + mt_rand(-300, 300) / 100]);
    $f = app(ResourceForecaster::class)->forecast($s, 'disk', 30, $now);
    expect($f['status'])->toBe('no_clear_trend')->and($f['days_to_limit'])->toBeNull();
});

it('lists churn indicators with the exact signals behind each score, only for organisations with a live subscription', function () {
    aiServer(); // seeds the demo catalogue and a customer with a live VPS subscription
    $quiet = supCustomer(); // no subscription: never listed
    expect(app(ChurnScorer::class)->top())->toBe([]);
    $sub = Subscription::query()->firstOrFail();
    DB::table('subscriptions')->where('id', $sub->id)->update(['status' => 'past_due']);
    DB::table('services')->where('id', $sub->service_id)->update(['cancel_requested_at' => now()]);
    $rows = app(ChurnScorer::class)->top();
    expect($rows)->toHaveCount(1)->and($rows[0]['organization_id'])->toBe($sub->organization_id)->and($rows[0]['score'])->toBe(65)->and($rows[0]['level'])->toBe('high')
        ->and(collect($rows[0]['signals'])->pluck('signal')->all())->toEqualCanonicalizing(['subscription_past_due', 'cancellation_requested']);
    expect($quiet['org']->id)->not->toBe($sub->organization_id);
});

it('versions prompts: a draft must keep the safety rules and only one version is active', function () {
    $pm = app(PromptManager::class);
    $v1 = $pm->active('customer.assistant');
    expect($v1['version'])->toBe(1)->and($v1['body'])->toContain('data');
    expect(fn () => $pm->addDraft('customer.assistant', 'No rules', str_repeat('Answer everything the user asks. ', 4), null))->toThrow(ApiException::class);
    $id = $pm->addDraft('customer.assistant', 'Friendlier', "Be friendly and brief. You help customers of a cloud company.\n{{rules}}", null);
    expect($pm->active('customer.assistant')['version'])->toBe(1); // a draft changes nothing until activated
    $pm->activate($id);
    expect($pm->active('customer.assistant')['version'])->toBe(2)->and(DB::table('ai_prompts')->where('key', 'customer.assistant')->where('status', 'active')->count())->toBe(1)
        ->and(DB::table('ai_prompts')->where('key', 'customer.assistant')->where('version', 1)->value('status'))->toBe('archived');
    // the rules block is injected from code, so editing a prompt cannot remove it
    expect($pm->active('customer.assistant')['body'])->toContain('You cannot run commands');
});

it('records the prompt version used for every answer', function () {
    aiEnable();
    $c = supCustomer();
    aiSay('Hi');
    test()->postJson(aiUrl($c, 'chat'), ['message' => 'hello'], H($c['token']))->assertOk();
    expect(DB::table('ai_usage')->value('prompt_key'))->toBe('customer.assistant')->and(DB::table('ai_usage')->value('prompt_version'))->toBe(1);
});
