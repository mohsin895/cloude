<?php

declare(strict_types=1);

use App\Core\Exceptions\ApiException;
use App\Modules\Compute\Models\ComputeOperation;
use App\Modules\Compute\Providers\ComputeFactory;
use App\Modules\Compute\Services\ComputeOperations;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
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
    $r = compReadyServer('prod-01');
    $this->r = $r;
    $this->c = $r['c'];
    $this->s = $r['server'];
    $this->fake = $r['fake'];
});

afterEach(fn () => ComputeFactory::fake(null));

function compTechnical(array $c): array
{
    $user = test()->addMember($c['org'], 'technical');
    $c2 = ['user' => $user, 'org' => $c['org'], 'token' => test()->signIn($user)];

    return $c2;
}

function compBilling(array $c): array
{
    $user = test()->addMember($c['org'], 'billing');

    return ['user' => $user, 'org' => $c['org'], 'token' => test()->signIn($user)];
}

it('shows a server only to members of the owning organisation', function () {
    $this->getJson(compPortal($this->c, $this->s->id), ordH($this->c))->assertOk()->assertJsonPath('data.hostname', 'prod-01');
    $other = ordCustomer();
    $this->getJson(compPortal($other, $this->s->id), ordH($other))->assertNotFound();
    // an id from another organisation is also not reachable through my own organisation's URL
    $this->postJson(compPortal($other, "{$this->s->id}/actions/stop"), [], compH($other))->assertNotFound();
    $this->getJson(compPortal($other), ordH($other))->assertOk()->assertJsonCount(0, 'data');
    $this->getJson(compPortal($this->c), ordH($this->c))->assertOk()->assertJsonCount(1, 'data');
    // guests are refused
    $this->getJson(compPortal($this->c, $this->s->id), ordGuest())->assertUnauthorized();
});

it('refuses members whose role has no access to services, for reading and for changing', function () {
    $b = compBilling($this->c); // the billing contact role has no services permissions
    $this->getJson(compPortal($b, $this->s->id), ordH($b))->assertForbidden();
    $this->getJson(compPortal($b), ordH($b))->assertForbidden();
    $this->postJson(compPortal($b, "{$this->s->id}/actions/stop"), [], compH($b))->assertForbidden();
    $this->postJson(compPortal($b, "{$this->s->id}/snapshots"), ['name' => 'x'], compH($b))->assertForbidden();
    $this->putJson(compPortal($b, "{$this->s->id}/rdns"), ['ip' => '203.0.113.10', 'ptr' => 'a.example.com'], compH($b))->assertForbidden();
    $this->postJson(compPortal($b, "{$this->s->id}/root-password"), [], compH($b))->assertForbidden();
    $this->postJson(compPortal($b, "{$this->s->id}/console"), [], compH($b))->assertForbidden();
    expect(ComputeOperation::query()->where('action', '!=', 'create')->count())->toBe(0);
});

it('lets technical members manage power but still never terminate or resize', function () {
    $t = compTechnical($this->c);
    $this->postJson(compPortal($t, "{$this->s->id}/actions/reboot"), [], compH($t))->assertStatus(202);
    compDrain();
    foreach (['terminate', 'resize', 'suspend', 'unsuspend', 'create', 'gpu_attach', 'delete', 'shell', 'exec'] as $action) {
        $this->postJson(compPortal($t, "{$this->s->id}/actions/{$action}"), ['cmd' => 'rm -rf /'], compH($t))->assertNotFound();
    }
    $this->postJson(compPortal($this->c, "{$this->s->id}/actions/terminate"), [], compH($this->c))->assertNotFound();
    expect(ComputeOperation::query()->whereIn('action', ['terminate', 'resize', 'suspend'])->count())->toBe(0)
        ->and($this->fake->count('step:delete'))->toBe(0);
});

it('requires the typed hostname and a human actor for destructive actions', function () {
    $os = $this->r['os'];
    $this->postJson(compPortal($this->c, "{$this->s->id}/reinstall"), ['os_template_id' => $os], compH($this->c))->assertStatus(422);
    $this->postJson(compPortal($this->c, "{$this->s->id}/reinstall"), ['os_template_id' => $os, 'confirm_hostname' => 'wrong-name'], compH($this->c))->assertStatus(422)->assertJsonPath('code', 'confirmation_required');
    expect(ComputeOperation::query()->where('action', 'reinstall')->count())->toBe(0);
    $this->postJson(compPortal($this->c, "{$this->s->id}/reinstall"), ['os_template_id' => $os, 'confirm_hostname' => 'PROD-01'], compH($this->c))->assertStatus(202);
    compDrain();
    expect($this->s->refresh()->status)->toBe('active')->and($this->fake->count('step:rebuild'))->toBe(1);

    // snapshot restore is destructive as well
    $snap = $this->postJson(compPortal($this->c, "{$this->s->id}/snapshots"), ['name' => 'before-upgrade'], compH($this->c))->assertStatus(202);
    compDrain();
    $id = DB::table('compute_snapshots')->where('server_id', $this->s->id)->value('id');
    expect($id)->not->toBeNull();
    $this->postJson(compPortal($this->c, "{$this->s->id}/snapshots/{$id}/restore"), [], compH($this->c))->assertStatus(422);
    $this->postJson(compPortal($this->c, "{$this->s->id}/snapshots/{$id}/restore"), ['confirm_hostname' => 'prod-01'], compH($this->c))->assertStatus(202);

    // the service layer refuses a non-human actor even with the right hostname (e.g. a job or the AI assistant)
    compDrain();
    expect(fn () => app(ComputeOperations::class)->enqueue($this->s->refresh(), 'reinstall', ['os_template_id' => $os], ['confirm_hostname' => 'prod-01'], null, null))
        ->toThrow(ApiException::class);
});

it('keeps infrastructure credentials and secrets out of every customer response', function () {
    $secret = (string) data_get($this->r['account']->credentials, 'token_secret');
    expect($secret)->not->toBe('');
    $t = compTechnical($this->c);
    $this->postJson(compPortal($t, "{$this->s->id}/actions/reboot"), [], compH($t))->assertStatus(202);
    compDrain();
    $paths = ['', "{$this->s->id}", "{$this->s->id}/operations", "{$this->s->id}/events", "{$this->s->id}/snapshots", "{$this->s->id}/backups", "{$this->s->id}/firewall"];
    $bodies = [];
    foreach ($paths as $p) {
        $bodies[] = $this->getJson(compPortal($this->c, $p), ordH($this->c))->assertOk()->getContent();
    }
    $bodies[] = $this->getJson(api("organizations/{$this->c['org']->id}/compute/options?plan_id=".ordPlan('vps', 'vps-2')), ordH($this->c))->assertOk()->getContent();
    $all = implode("\n", $bodies);
    foreach ([$secret, 'token_secret', 'credentials', 'provider_ref', 'pve.example.test', 'agent_token_hash', 'compute_secrets', 'Pw-'] as $needle) {
        expect($all)->not->toContain($needle);
    }
    // an order's provider-side errors are not shown verbatim either
    expect(json_encode(DB::table('compute_operation_logs')->get()))->not->toContain($secret);
});

it('does not let one organisation use another organisation\'s SSH key or image', function () {
    $other = ordCustomer();
    $foreignKey = compSshKey($other, 'theirs');
    $this->postJson(compPortal($this->c, "{$this->s->id}/reinstall"), ['os_template_id' => $this->r['os'], 'confirm_hostname' => 'prod-01', 'ssh_key_ids' => [$foreignKey]], compH($this->c))->assertStatus(422);
    $this->deleteJson(api("organizations/{$this->c['org']->id}/ssh-keys/{$foreignKey}"), [], ordH($this->c))->assertNotFound();
    // an image that belongs to another provider account is refused
    $foreignOs = compOs(compAccount('hetzner_cloud'));
    $this->postJson(compPortal($this->c, "{$this->s->id}/reinstall"), ['os_template_id' => $foreignOs, 'confirm_hostname' => 'prod-01'], compH($this->c))->assertStatus(422);
    expect(ComputeOperation::query()->where('action', 'reinstall')->count())->toBe(0);
});

it('shows the password exactly once and writes an audit event without the value', function () {
    $first = $this->postJson(compPortal($this->c, "{$this->s->id}/root-password"), [], compH($this->c))->assertOk()->json('data.password');
    $this->postJson(compPortal($this->c, "{$this->s->id}/root-password"), [], compH($this->c))->assertNotFound();
    $events = DB::table('server_events')->where(['server_id' => $this->s->id, 'type' => 'password_revealed'])->get();
    expect($events)->toHaveCount(1)->and(json_encode($events))->not->toContain($first);
});

it('refuses actions that need an Idempotency-Key without one', function () {
    $this->postJson(compPortal($this->c, "{$this->s->id}/actions/reboot"), [], ordH($this->c))->assertStatus(428);
});

it('limits staff: read needs services.view, change needs compute.manage, and the audit trail records who', function () {
    $support = ordStaff('support');
    $this->getJson(api('staff/compute/servers'), $support['h'])->assertOk();
    $this->postJson(api("staff/compute/servers/{$this->s->id}/actions/reboot"), [], $support['h'] + ['Idempotency-Key' => 'support-reboot-0000001'])->assertForbidden();
    $this->postJson(api('staff/compute/accounts'), ['label' => 'x'], $support['h'])->assertForbidden();

    $admin = ordStaff('super-admin');
    $res = $this->postJson(api("staff/compute/servers/{$this->s->id}/actions/reboot"), [], $admin['h'] + ['Idempotency-Key' => 'admin-reboot-00000002']);
    expect($res->status())->toBe(202);
    compDrain();
    $op = ComputeOperation::query()->where('action', 'reboot')->firstOrFail();
    expect($op->requested_by_type)->toBe('staff_users')->and($op->requested_by_id)->toBe($admin['staff']->id)->and($op->status)->toBe('succeeded');
    // staff terminate needs the hostname typed back
    $this->postJson(api("staff/compute/servers/{$this->s->id}/actions/terminate"), [], $admin['h'] + ['Idempotency-Key' => 'admin-terminate-00000003'])->assertStatus(422);
});

it('never returns credentials from the staff account endpoints', function () {
    $admin = ordStaff('super-admin');
    $secret = (string) data_get($this->r['account']->credentials, 'token_secret');
    $body = $this->getJson(api('staff/compute/accounts'), $admin['h'])->assertOk()->getContent();
    expect($body)->not->toContain($secret)->and($body)->toContain('credentials_set'); // names of stored fields only, never values
    $create = $this->postJson(api('staff/compute/accounts'), ['adapter' => 'proxmox', 'label' => 'New PVE', 'endpoint' => 'pve2.example.test:8006', 'credentials' => ['token_id' => 'a@pam!b', 'token_secret' => 'NEW-SECRET-VALUE'], 'settings' => ['node' => 'pve2']], $admin['h']);
    expect($create->status())->toBe(201, $create->getContent())->and($create->getContent())->not->toContain('NEW-SECRET-VALUE');
    expect(DB::table('provider_accounts')->where('label', 'New PVE')->value('credentials'))->not->toContain('NEW-SECRET-VALUE'); // stored encrypted
});

it('lists only the images a server can be reinstalled with', function () {
    compOs($this->r['account'], ['min_disk_gb' => 500, 'name' => 'Too big']);
    compOs($this->r['account'], ['kind' => 'gpu_driver', 'name' => 'CUDA image']);
    compOs(compAccount('hetzner_cloud'), ['name' => 'Foreign']);
    $body = $this->getJson(compPortal($this->c, "{$this->s->id}/images"), ordH($this->c))->assertOk()->getContent();
    expect($body)->toContain('Ubuntu 24.04')->and($body)->not->toContain('Too big')->and($body)->not->toContain('CUDA image')->and($body)->not->toContain('Foreign');
    $other = ordCustomer();
    $this->getJson(compPortal($other, "{$this->s->id}/images"), ordH($other))->assertNotFound();
});
