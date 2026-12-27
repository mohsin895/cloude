<?php

declare(strict_types=1);

use App\Modules\Hosting\Models\HostingOperation;
use App\Modules\Hosting\Panels\PanelException;
use App\Modules\Hosting\Panels\PanelFactory;
use App\Modules\Hosting\Services\HostingOperations;
use App\Modules\Orders\Models\Order;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\SubscriptionEngine;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    Notification::fake();
    $this->seed(DemoContentSeeder::class);
    config(['nelsis.portal_url' => 'http://localhost:3000']);
    foreach (['auth', 'cart', 'checkout', 'payments'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }
    $this->c = ordCustomer();
    $this->server = hostServer();
    $this->package = hostPackage();
});

afterEach(fn () => PanelFactory::fake(null));

it('provisions a paid hosting order on the panel and activates only after the panel confirms', function () {
    $panel = hostFake();
    $orderId = hostOrder($this->c);

    $a = hostAccountFor($orderId);
    expect($a)->not->toBeNull()
        ->and($a->status)->toBe('active')
        ->and($a->hosting_server_id)->toBe($this->server->id)
        ->and($a->panel_username)->toMatch('/^[a-z][a-z0-9]{7}$/')
        ->and($a->primary_domain)->toBe('rahman-traders.com')
        ->and($a->package_ref)->toBe('nelsis_plus')
        ->and($a->server_ref)->toBe('ref-'.$a->panel_username)
        ->and($panel->accounts[$a->panel_username]['package'])->toBe('nelsis_plus')
        ->and($panel->calls)->toContain('createAccount')
        // Read back before activating: the call after createAccount is accountInfo.
        ->and($panel->calls[array_search('createAccount', $panel->calls, true) + 1])->toBe('accountInfo')
        ->and($a->usage['disk_mb'])->toEqual(512); // first usage figures are read right after creation

    $order = Order::query()->findOrFail($orderId);
    expect($order->status)->toBe('active')
        ->and($order->items()->first()->services()->first()->status)->toBe('active')
        ->and(DB::table('provisioning_jobs')->where('service_id', $a->service_id)->value('status'))->toBe('succeeded')
        ->and(Subscription::query()->where('service_id', $a->service_id)->exists())->toBeTrue();

    // The password was random, used once, and is gone from our database.
    $op = HostingOperation::query()->where(['hosting_account_id' => $a->id, 'action' => 'create'])->firstOrFail();
    expect(strlen($panel->passwords[$a->panel_username]))->toBe(20)
        ->and($op->status)->toBe('succeeded')
        ->and(DB::table('hosting_operations')->where('id', $op->id)->value('secrets'))->toBeNull();
});

it('never shows a hosting account as active when the panel refuses it', function () {
    $panel = hostFake();
    $panel->failNext('createAccount', PanelException::permanent('cPanel: Sorry, the domain is already set up on this server.'));
    $orderId = hostOrder($this->c);

    $a = hostAccountFor($orderId);
    $service = Order::query()->findOrFail($orderId)->items()->first()->services()->first();
    expect($a->status)->toBe('failed')
        ->and($a->status_message)->toContain('already set up')
        ->and($service->status)->toBe('failed')
        ->and(Order::query()->find($orderId)->items()->first()->status)->toBe('failed')
        ->and($panel->accounts)->toBe([])
        ->and(Subscription::query()->where('service_id', $service->id)->exists())->toBeFalse();

    // The customer sees a plain message, not the panel's internals; staff see the panel's reason.
    $this->getJson(hostPortal($this->c, $a->id), ordH($this->c))->assertOk()->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.status_message', 'The hosting account could not be set up on the control panel. Our team has been notified and will contact you.');
    $this->getJson(api("staff/hosting/accounts/{$a->id}"), ordStaff('support')['h'])->assertOk()->assertJsonPath('data.status_message', 'cPanel: Sorry, the domain is already set up on this server.');
});

it('does not activate when the panel says OK but never lists the account', function () {
    $panel = hostFake();
    $panel->silentCreate = true;
    $orderId = hostOrder($this->c);

    $a = hostAccountFor($orderId);
    $op = HostingOperation::query()->where(['hosting_account_id' => $a->id, 'action' => 'create'])->firstOrFail();
    expect($a->status)->toBe('provisioning')->and($op->status)->toBe('retrying')->and($op->error_kind)->toBe('transient')
        ->and(Order::query()->find($orderId)->items()->first()->services()->first()->status)->not->toBe('active');
});

it('retries transient failures with backoff, then succeeds without creating twice', function () {
    $panel = hostFake();
    $panel->failNext('createAccount', PanelException::transient('Could not reach the panel.'), 2);
    $orderId = hostOrder($this->c);
    $a = hostAccountFor($orderId);
    $op = HostingOperation::query()->where(['hosting_account_id' => $a->id, 'action' => 'create'])->firstOrFail();
    expect($op->status)->toBe('retrying')->and($op->attempts)->toBe(1)->and($op->next_attempt_at->diffInSeconds(now(), true))->toBeGreaterThan(20);

    app(HostingOperations::class)->run($op->id); // too early: nothing happens
    expect($op->refresh()->attempts)->toBe(1);

    $this->travel(31)->seconds();
    app(HostingOperations::class)->run($op->id);
    expect($op->refresh()->status)->toBe('retrying')->and($op->attempts)->toBe(2);

    $this->travel(3)->minutes();
    expect(app(HostingOperations::class)->dispatchDue())->toBeGreaterThanOrEqual(1); // the scheduler's safety net runs it
    expect($op->refresh()->status)->toBe('succeeded')->and($a->refresh()->status)->toBe('active')
        ->and(collect($panel->calls)->filter(fn ($c) => $c === 'createAccount')->count())->toBe(3);
});

it('confirms an account a timed-out attempt already created instead of creating it again', function () {
    $panel = hostFake();
    // First attempt: the panel created the account but the answer was lost.
    $panel->failNext('accountInfo', PanelException::transient('timeout'), 0);
    $orderId = hostOrder($this->c);
    $a = hostAccountFor($orderId);
    $op = HostingOperation::query()->where(['hosting_account_id' => $a->id, 'action' => 'create'])->firstOrFail();
    // Simulate: reset to retrying while the account exists at the panel.
    DB::table('hosting_operations')->where('id', $op->id)->update(['status' => 'retrying', 'next_attempt_at' => now()->subSecond()]);
    $a->forceFill(['status' => 'provisioning'])->save();
    $before = collect($panel->calls)->filter(fn ($c) => $c === 'createAccount')->count();
    app(HostingOperations::class)->run($op->id);
    expect(collect($panel->calls)->filter(fn ($c) => $c === 'createAccount')->count())->toBe($before)
        ->and($op->refresh()->result['existing'] ?? false)->toBeTrue()
        ->and($a->refresh()->status)->toBe('active');
});

it('gives up after the last attempt and lets staff retry', function () {
    config(['nelsis.hosting.max_attempts' => 2]);
    $panel = hostFake();
    $panel->failNext('createAccount', PanelException::transient('Could not reach the panel.'), 10);
    $orderId = hostOrder($this->c);
    $a = hostAccountFor($orderId);
    $op = HostingOperation::query()->where(['hosting_account_id' => $a->id, 'action' => 'create'])->firstOrFail();
    $this->travel(1)->minutes();
    app(HostingOperations::class)->run($op->id);
    expect($op->refresh()->status)->toBe('dead')->and($a->refresh()->status)->toBe('failed')
        ->and(DB::table('hosting_operations')->where('id', $op->id)->value('secrets'))->toBeNull();

    // Staff fix the panel and retry: a fresh random password, and the order completes.
    $panel->fail = [];
    $this->postJson(api("staff/hosting/operations/{$op->id}/retry"), [], ordStaff('support')['h'])->assertStatus(202);
    expect($a->refresh()->status)->toBe('active')
        ->and(Order::query()->find($orderId)->status)->toBe('active')
        ->and(HostingOperation::query()->where(['hosting_account_id' => $a->id, 'action' => 'create'])->count())->toBe(2);
});

it('sends to staff as a manual task when no tested server has room', function () {
    $this->server->forceFill(['status' => 'pending_test', 'last_check_ok' => null])->save();
    hostFake();
    $orderId = hostOrder($this->c);
    $service = Order::query()->findOrFail($orderId)->items()->first()->services()->first();
    expect(hostAccountFor($orderId))->toBeNull()
        ->and($service->status)->not->toBe('active')
        ->and(DB::table('provisioning_jobs')->where('service_id', $service->id)->value('response'))->toContain('No tested control panel server');

    // The database refuses an untested active server outright.
    expect(fn () => DB::transaction(fn () => DB::table('hosting_servers')->where('id', $this->server->id)->update(['status' => 'active'])))->toThrow(QueryException::class);
});

it('suspends at the panel when billing suspends, and reactivates when paid', function () {
    $panel = hostFake();
    $orderId = hostOrder($this->c);
    $a = hostAccountFor($orderId);
    $sub = Subscription::query()->where('service_id', $a->service_id)->firstOrFail();

    DB::transaction(fn () => app(SubscriptionEngine::class)->suspend($sub, 'overdue'));
    expect($panel->accounts[$a->panel_username]['suspended'])->toBeTrue()
        ->and($a->refresh()->status)->toBe('suspended')
        ->and(DB::table('provisioning_jobs')->where(['service_id' => $a->service_id, 'action' => 'suspend'])->value('status'))->toBe('succeeded');

    DB::transaction(fn () => app(SubscriptionEngine::class)->reinstate($sub->refresh()));
    expect($panel->accounts[$a->panel_username]['suspended'])->toBeFalse()->and($a->refresh()->status)->toBe('active');
});

it('terminates only after staff confirm, with the username typed', function () {
    $panel = hostFake();
    $orderId = hostOrder($this->c);
    $a = hostAccountFor($orderId);
    $staff = ordStaff('support');

    $this->postJson(api("staff/hosting/accounts/{$a->id}/terminate"), ['reason' => 'Cancelled contract', 'confirm' => true, 'username' => 'wrong'], $staff['h'])->assertStatus(422);
    expect($panel->accounts)->toHaveKey($a->panel_username);
    $this->postJson(api("staff/hosting/accounts/{$a->id}/terminate"), ['reason' => 'Cancelled contract', 'confirm' => true, 'username' => $a->panel_username], $staff['h'])->assertStatus(202);
    expect($panel->accounts)->not->toHaveKey($a->panel_username)
        ->and($a->refresh()->status)->toBe('terminated')
        ->and(DB::table('services')->where('id', $a->service_id)->value('status'))->toBe('terminated');

    // Read-only staff cannot act at all.
    $this->postJson(api("staff/hosting/accounts/{$a->id}/sync"), [], ordStaff('read-only')['h'])->assertForbidden();
});

it('accepts signed webhooks once, refuses bad signatures, and checks the panel instead of trusting the payload', function () {
    $panel = hostFake();
    $a = hostAccountFor(hostOrder($this->c));
    $panel->accounts[$a->panel_username]['suspended'] = true; // suspended directly in WHM

    $body = json_encode(['type' => 'account.suspended', 'username' => $a->panel_username]);
    $ts = (string) time();
    $sig = hash_hmac('sha256', $ts.'.'.$body, $this->server->webhook_secret);
    $send = fn (string $sig, string $ts, string $id = 'evt-000000001') => $this->call('POST', "/api/v1/hosting/webhooks/{$this->server->id}", [], [], [],
        ['HTTP_X_NELSIS_EVENT_ID' => $id, 'HTTP_X_NELSIS_TIMESTAMP' => $ts, 'HTTP_X_NELSIS_SIGNATURE' => $sig, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body);

    $send(($sig[0] === '0' ? '1' : '0').substr($sig, 1), $ts)->assertStatus(401);
    $send($sig, (string) (time() - 3600))->assertStatus(401);
    $send($sig, $ts)->assertOk()->assertJsonPath('data.status', 'processed');
    $send($sig, $ts)->assertOk(); // replay: same event, nothing new
    expect(DB::table('hosting_webhook_events')->count())->toBe(1)
        ->and(HostingOperation::query()->where(['hosting_account_id' => $a->id, 'action' => 'sync'])->where('params->trigger', 'webhook')->count())->toBe(1)
        ->and($a->refresh()->status)->toBe('suspended')
        ->and($a->usage['disk_mb'])->toEqual(512);
});

it('moves an account to another server step by step', function () {
    $panel = hostFake();
    $a = hostAccountFor(hostOrder($this->c));
    $target = hostServer('cpanel', ['name' => 'cPanel SG-2']);
    $staff = ordStaff('super-admin');

    $m = $this->postJson(api("staff/hosting/accounts/{$a->id}/migrate"), ['to_server_id' => $target->id], $staff['h'])->assertCreated()->json('data');
    $steps = collect(DB::table('hosting_migrations')->where('id', $m['id'])->value('steps') ? json_decode(DB::table('hosting_migrations')->where('id', $m['id'])->value('steps'), true) : [])->keyBy('key');
    expect($steps['create_target']['status'])->toBe('done');
    // Same panel fake: the target create found the existing account; a real target server gets its own.
    $this->postJson(api("staff/hosting/migrations/{$m['id']}/switch"), ['note' => 'DNS updated', 'confirm' => true], ordStaff('super-admin')['h'])->assertStatus(409); // copy not confirmed
    $this->postJson(api("staff/hosting/migrations/{$m['id']}/copy_data"), ['note' => 'Transferred with WHM Transfer Tool', 'confirm' => true], ordStaff('super-admin')['h'])->assertOk();
    $this->postJson(api("staff/hosting/migrations/{$m['id']}/switch"), ['note' => 'DNS updated', 'confirm' => true], ordStaff('super-admin')['h'])->assertOk()->assertJsonPath('data.status', 'completed');
    expect($a->refresh()->hosting_server_id)->toBe($target->id);
});

it('adds and tests servers with write-only credentials and refuses insecure TLS', function () {
    $panel = hostFake();
    $admin = ordStaff('super-admin');
    $res = $this->postJson(api('staff/hosting/servers'), ['name' => 'DA BD-1', 'panel' => 'directadmin', 'hostname' => 'da1.example.test', 'username' => 'admin',
        'credentials' => 'secret-login-key-123'], $admin['h'])->assertCreated()->assertJsonPath('data.test.ok', true)->assertJsonPath('data.port', 2222)->json('data');
    expect(json_encode($res))->not->toContain('secret-login-key')
        ->and(DB::table('hosting_servers')->where('id', $res['id'])->value('credentials'))->not->toContain('secret-login-key'); // encrypted at rest

    $this->postJson(api("staff/hosting/servers/{$res['id']}/status"), ['status' => 'active'], ordStaff('super-admin')['h'])->assertOk()->assertJsonPath('data.status', 'active');
    $this->postJson(api('staff/hosting/servers'), ['name' => 'X', 'panel' => 'plesk', 'hostname' => 'p.example.test', 'username' => 'admin', 'credentials' => 'abcdefgh123', 'verify_tls' => false],
        ordStaff('super-admin')['h'])->assertStatus(422);
    $this->postJson(api('staff/hosting/servers'), ['name' => 'X', 'panel' => 'plesk', 'hostname' => 'p.example.test', 'username' => 'admin', 'credentials' => 'abcdefgh123'],
        ordStaff('support')['h'])->assertForbidden();

    // A failing test is recorded and keeps the server out of use.
    $panel->failNext('test', PanelException::config('The panel refused the credentials (HTTP 401).'));
    $this->postJson(api("staff/hosting/servers/{$res['id']}/test"), [], ordStaff('super-admin')['h'])->assertOk()->assertJsonPath('data.test.ok', false)->assertJsonPath('data.status', 'error');

    config(['nelsis.hosting.allow_private_hosts' => false]);
    $this->postJson(api('staff/hosting/servers'), ['name' => 'Y', 'panel' => 'cpanel', 'hostname' => '127.0.0.1', 'username' => 'root', 'credentials' => 'abcdefgh123'],
        ordStaff('super-admin')['h'])->assertStatus(422)->assertJsonPath('code', 'hosting.host_private');
});
