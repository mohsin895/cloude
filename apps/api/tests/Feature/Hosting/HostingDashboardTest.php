<?php

declare(strict_types=1);

use App\Modules\Hosting\Models\HostingAccount;
use App\Modules\Hosting\Models\HostingOperation;
use App\Modules\Hosting\Panels\PanelFactory;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

beforeEach(function () {
    Notification::fake();
    $this->seed(DemoContentSeeder::class);
    config(['nelsis.portal_url' => 'http://localhost:3000']);
    foreach (['auth', 'cart', 'checkout', 'payments'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }
    $this->c = ordCustomer();
    $this->server = hostServer();
    hostPackage();
    $this->panel = hostFake();
    $this->a = hostAccountFor(hostOrder($this->c));
});

afterEach(fn () => PanelFactory::fake(null));

it('shows the account with the panel’s confirmed status, server details and features', function () {
    $this->getJson(hostPortal($this->c, ''), ordH($this->c))->assertOk()->assertJsonCount(1, 'data');
    $d = $this->getJson(hostPortal($this->c, $this->a->id), ordH($this->c))->assertOk()->json('data');
    expect($d['status'])->toBe('active')->and($d['managed'])->toBeTrue()->and($d['server']['nameservers'])->toBe(['ns1.example.test', 'ns2.example.test'])
        ->and($d['server']['panel_url'])->toBe("https://{$this->server->hostname}:2083")
        ->and($d['capabilities']['databases'])->toBeTrue()->and($d['can_manage'])->toBeTrue()
        ->and($d)->not->toHaveKey('credentials');
    // Never the server's credentials or internal ids.
    expect(json_encode($d))->not->toContain($this->server->credentials);

    $other = ordCustomer();
    $this->getJson(hostPortal($other, $this->a->id), ordH($other))->assertNotFound();
});

it('creates databases with the panel prefix, enforces the plan limit and never stores the password', function () {
    $this->postJson(hostPortal($this->c, "{$this->a->id}/databases"), ['name' => 'shop', 'password' => 'short'], hostH($this->c))->assertStatus(422);
    $this->postJson(hostPortal($this->c, "{$this->a->id}/databases"), ['name' => 'Shop;DROP', 'password' => 'Correct-Horse-9'], hostH($this->c))->assertStatus(422);
    $this->postJson(hostPortal($this->c, "{$this->a->id}/databases"), ['name' => 'shop', 'password' => 'Correct-Horse-9'], ordH($this->c))->assertStatus(428); // no Idempotency-Key

    $key = Str::random(32);
    $op = $this->postJson(hostPortal($this->c, "{$this->a->id}/databases"), ['name' => 'shop', 'password' => 'Correct-Horse-9'], ordH($this->c, ['Idempotency-Key' => $key]))
        ->assertStatus(202)->assertJsonPath('data.label', 'Create database')->json('data');
    $this->postJson(hostPortal($this->c, "{$this->a->id}/databases"), ['name' => 'shop', 'password' => 'Correct-Horse-9'], ordH($this->c, ['Idempotency-Key' => $key]))
        ->assertHeader('Idempotent-Replayed', 'true');
    $u = $this->a->panel_username;
    expect($this->panel->databases[$u])->toBe(["{$u}_shop"])
        ->and(HostingOperation::query()->find($op['id'])->status)->toBe('succeeded')
        ->and(DB::table('hosting_operations')->where('id', $op['id'])->value('secrets'))->toBeNull()
        ->and(DB::table('hosting_operations')->where('id', $op['id'])->value('params'))->not->toContain('Correct-Horse');

    $list = $this->getJson(hostPortal($this->c, "{$this->a->id}/databases"), ordH($this->c))->assertOk();
    expect($list->json('meta.prefix'))->toBe("{$u}_")->and($list->json('data.0.name'))->toBe("{$u}_shop");

    $this->postJson(hostPortal($this->c, "{$this->a->id}/databases"), ['name' => 'blog', 'password' => 'Correct-Horse-9'], hostH($this->c))->assertStatus(202);
    $this->postJson(hostPortal($this->c, "{$this->a->id}/databases"), ['name' => 'third', 'password' => 'Correct-Horse-9'], hostH($this->c))->assertStatus(409)->assertJsonPath('code', 'hosting.limit');

    $this->deleteJson(hostPortal($this->c, "{$this->a->id}/databases/{$u}_blog"), [], hostH($this->c))->assertStatus(422); // confirm required
    $this->deleteJson(hostPortal($this->c, "{$this->a->id}/databases/{$u}_blog"), ['confirm' => true], hostH($this->c))->assertStatus(202);
    expect($this->panel->databases[$u])->toBe(["{$u}_shop"]);
});

it('manages FTP accounts inside the home directory only', function () {
    $this->postJson(hostPortal($this->c, "{$this->a->id}/ftp"), ['login' => 'deploy', 'password' => 'Correct-Horse-9', 'directory' => '../../etc'], hostH($this->c))->assertStatus(422);
    $this->postJson(hostPortal($this->c, "{$this->a->id}/ftp"), ['login' => 'deploy', 'password' => 'Correct-Horse-9', 'directory' => 'public_html/uploads'], hostH($this->c))->assertStatus(202);
    $login = 'deploy@'.$this->a->primary_domain;
    $this->getJson(hostPortal($this->c, "{$this->a->id}/ftp"), ordH($this->c))->assertOk()->assertJsonPath('data.0.login', $login);
    $this->deleteJson(hostPortal($this->c, "{$this->a->id}/ftp/{$login}"), [], hostH($this->c))->assertStatus(202);
    expect($this->panel->ftp[$this->a->panel_username])->toBe([]);
});

it('edits DNS records with validated values, for the account’s own domain only', function () {
    $base = hostPortal($this->c, "{$this->a->id}/dns");
    $this->postJson($base, ['type' => 'A', 'name' => 'www', 'value' => 'not-an-ip'], hostH($this->c))->assertStatus(422);
    $this->postJson($base, ['type' => 'TXT', 'name' => '@', 'value' => 'v=spf1 "evil'], hostH($this->c))->assertStatus(422);
    $this->postJson($base, ['type' => 'SRV', 'name' => '@', 'value' => 'x'], hostH($this->c))->assertStatus(422);
    $this->postJson($base, ['type' => 'A', 'name' => 'www', 'value' => '203.0.113.7', 'domain' => 'someone-else.com'], hostH($this->c))->assertStatus(422);
    $this->postJson($base, ['type' => 'MX', 'name' => '@', 'value' => 'mail.example.net'], hostH($this->c))->assertStatus(422); // priority required
    $this->postJson($base, ['type' => 'A', 'name' => 'www', 'value' => '203.0.113.7', 'ttl' => 600], hostH($this->c))->assertStatus(202);
    $this->postJson($base, ['type' => 'MX', 'name' => '@', 'value' => 'mail.example.net', 'priority' => 10, 'domain' => 'shop.'.$this->a->primary_domain], hostH($this->c))->assertStatus(202);

    $zone = $this->getJson($base, ordH($this->c))->assertOk()->json('data');
    expect($zone)->toHaveCount(1)->and($zone[0])->toMatchArray(['type' => 'A', 'name' => 'www', 'value' => '203.0.113.7', 'ttl' => 600]);
    $this->postJson("{$base}/delete", ['id' => $zone[0]['id']], hostH($this->c))->assertStatus(202);
    $this->postJson("{$base}/delete", ['id' => 'nope'], hostH($this->c))->assertNotFound();
    expect($this->panel->dns[$this->a->primary_domain])->toBe([]);
});

it('installs a certificate only if it matches the key and the domain', function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    $make = function (string $cn) use ($key) {
        $csr = openssl_csr_new(['commonName' => $cn], $key);
        openssl_x509_export(openssl_csr_sign($csr, null, $key, 30), $cert);

        return $cert;
    };
    openssl_pkey_export($key, $pem);
    $other = openssl_pkey_new(['private_key_bits' => 2048]);
    openssl_pkey_export($other, $otherPem);
    $base = hostPortal($this->c, "{$this->a->id}/ssl");
    $domain = $this->a->primary_domain;

    $this->postJson($base, ['domain' => $domain, 'certificate' => 'garbage', 'private_key' => $pem], hostH($this->c))->assertStatus(422)->assertJsonPath('code', 'hosting.ssl_cert');
    $this->postJson($base, ['domain' => $domain, 'certificate' => $make($domain), 'private_key' => $otherPem], hostH($this->c))->assertStatus(422)->assertJsonPath('code', 'hosting.ssl_key');
    $this->postJson($base, ['domain' => $domain, 'certificate' => $make('other.example'), 'private_key' => $pem], hostH($this->c))->assertStatus(422)->assertJsonPath('code', 'hosting.ssl_name');
    $op = $this->postJson($base, ['domain' => $domain, 'certificate' => $make($domain), 'private_key' => $pem], hostH($this->c))->assertStatus(202)->json('data');
    expect($this->panel->calls)->toContain('installSsl')
        ->and(DB::table('hosting_operations')->where('id', $op['id'])->value('secrets'))->toBeNull();
    $this->postJson("{$base}/auto", [], hostH($this->c))->assertStatus(202);
    expect($this->panel->calls)->toContain('requestAutoSsl');
});

it('hides features the panel adapter cannot do and checks roles', function () {
    $this->panel->caps = ['backups' => false, 'sso' => false];
    $this->getJson(hostPortal($this->c, $this->a->id), ordH($this->c))->assertJsonPath('data.capabilities.backups', false);
    $this->getJson(hostPortal($this->c, "{$this->a->id}/backups"), ordH($this->c))->assertStatus(409)->assertJsonPath('code', 'hosting.unsupported');
    $this->postJson(hostPortal($this->c, "{$this->a->id}/sso"), [], ordH($this->c))->assertStatus(409);

    // A technical member can read; only those with services.manage change things (the owner can).
    $this->postJson(hostPortal($this->c, "{$this->a->id}/password"), ['password' => 'Correct-Horse-9'], hostH($this->c))->assertStatus(202);
    expect($this->panel->passwords[$this->a->panel_username])->toBe('Correct-Horse-9');
    $logs = DB::table('hosting_operation_logs')->pluck('request_excerpt')->implode(' ');
    expect($logs)->not->toContain('Correct-Horse-9');
});

it('refuses changes while the account is suspended at the panel', function () {
    $this->a->forceFill(['status' => 'suspended'])->save();
    $this->postJson(hostPortal($this->c, "{$this->a->id}/databases"), ['name' => 'shop', 'password' => 'Correct-Horse-9'], hostH($this->c))->assertStatus(409)->assertJsonPath('code', 'hosting.state');
    $this->getJson(hostPortal($this->c, "{$this->a->id}/databases"), ordH($this->c))->assertOk(); // reading still works
});

it('lets a reseller create and manage client accounts within the plan limit', function () {
    $reseller = HostingAccount::query()->findOrFail($this->a->id);
    $reseller->forceFill(['is_reseller' => true, 'limits' => ['max_accounts' => 1]])->save();
    $base = hostPortal($this->c, "{$this->a->id}/sub-accounts");

    $this->postJson($base, ['domain' => 'client-one.com', 'email' => 'owner@client-one.com', 'package' => "{$reseller->panel_username}_basic"], hostH($this->c))->assertStatus(202);
    $sub = HostingAccount::query()->where('parent_account_id', $reseller->id)->firstOrFail();
    expect($sub->status)->toBe('active')->and($this->panel->accounts[$sub->panel_username]['owner'])->toBe($reseller->panel_username);
    $this->postJson($base, ['domain' => 'client-two.com', 'email' => 'a@client-two.com', 'package' => 'basic'], hostH($this->c))->assertStatus(409)->assertJsonPath('code', 'hosting.limit');
    $this->getJson($base, ordH($this->c))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.limit', 1);

    $this->postJson("{$base}/{$sub->id}/suspend", [], hostH($this->c))->assertStatus(202);
    expect($sub->refresh()->status)->toBe('suspended');
    $this->postJson("{$base}/{$sub->id}/terminate", ['confirm' => true, 'domain' => 'wrong.com'], hostH($this->c))->assertStatus(422);
    $this->postJson("{$base}/{$sub->id}/terminate", ['confirm' => true, 'domain' => 'client-one.com'], hostH($this->c))->assertStatus(202);
    expect($sub->refresh()->status)->toBe('terminated');

    // A non-reseller account has no client accounts.
    $reseller->forceFill(['is_reseller' => false])->save();
    $this->getJson($base, ordH($this->c))->assertStatus(409);
});

it('refreshes usage from the panel on request and on schedule', function () {
    $this->postJson(hostPortal($this->c, "{$this->a->id}/refresh"), [], ordH($this->c))->assertStatus(202);
    expect($this->a->refresh()->usage['disk_mb'])->toEqual(512)->and($this->a->usage_synced_at)->not->toBeNull();
    $this->artisan('nelsis:hosting:sync')->assertSuccessful();
    $this->artisan('nelsis:hosting:sync')->assertSuccessful(); // same hour: no second refresh
    expect(HostingOperation::query()->where(['hosting_account_id' => $this->a->id, 'action' => 'sync'])->where('params->trigger', 'schedule')->count())->toBe(1)
        ->and(HostingOperation::query()->where(['hosting_account_id' => $this->a->id, 'action' => 'sync'])->where('params->trigger', 'created')->count())->toBe(1); // first figures right after creation
});

it('keeps unmanaged (demo) accounts read-only', function () {
    $this->a->forceFill(['status' => 'unmanaged', 'hosting_server_id' => null])->save();
    $this->getJson(hostPortal($this->c, $this->a->id), ordH($this->c))->assertOk()->assertJsonPath('data.managed', false)->assertJsonPath('data.capabilities.databases', false);
    $this->getJson(hostPortal($this->c, "{$this->a->id}/databases"), ordH($this->c))->assertStatus(409)->assertJsonPath('code', 'hosting.unmanaged');
});
