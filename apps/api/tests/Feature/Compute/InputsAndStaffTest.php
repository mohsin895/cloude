<?php

declare(strict_types=1);

use App\Modules\Compute\Providers\ComputeFactory;
use App\Modules\Compute\Services\ComputeValidation;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    Notification::fake();
    $this->seed(DemoContentSeeder::class);
    config(['nelsis.portal_url' => 'http://localhost:3000', 'nelsis.compute.allow_private_hosts' => true]);
    foreach (['auth', 'cart', 'checkout', 'payments'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }
    $this->account = compAccount();
    $this->fake = compFake($this->account);
    $this->os = compOs($this->account);
    compProfile($this->account);
    $this->c = ordCustomer();
});

afterEach(fn () => ComputeFactory::fake(null));

/** An RSA public key blob with the given modulus size, in authorized_keys format. */
function rsaKey(int $bits): string
{
    $mpint = fn (string $b) => pack('N', strlen($b) + (ord($b[0]) & 0x80 ? 1 : 0)).(ord($b[0]) & 0x80 ? "\0" : '').$b;
    $blob = pack('N', 7).'ssh-rsa'.$mpint("\x01\x00\x01").$mpint("\x80".str_repeat("\x11", intdiv($bits, 8) - 1));

    return 'ssh-rsa '.base64_encode($blob).' test';
}

it('accepts real public keys and refuses everything else', function () {
    expect(ComputeValidation::sshKey(COMP_KEY))->toMatchArray(['algorithm' => 'ssh-ed25519'])->and(ComputeValidation::sshKey(COMP_KEY)['fingerprint'])->toStartWith('SHA256:');
    expect(ComputeValidation::sshKey(rsaKey(4096)))->not->toBeNull()->and(ComputeValidation::sshKey(rsaKey(2048)))->not->toBeNull()->and(ComputeValidation::sshKey(rsaKey(1024)))->toBeNull();
    foreach (['', 'hello', '-----BEGIN OPENSSH PRIVATE KEY-----', 'ssh-ed25519 notbase64!!', 'ssh-rsa AAAA', "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl\nssh-ed25519 AAAA", 'command="rm -rf /" '.COMP_KEY,
        'ssh-rsa '.explode(' ', COMP_KEY)[1]] as $bad) {
        expect(ComputeValidation::sshKey($bad))->toBeNull($bad);
    }
});

it('saves keys per organisation, rejects duplicates and private keys, and removes them', function () {
    $base = api("organizations/{$this->c['org']->id}/ssh-keys");
    $id = $this->postJson($base, ['name' => 'laptop', 'public_key' => COMP_KEY], ordH($this->c))->assertCreated()->assertJsonPath('data.algorithm', 'ssh-ed25519')->json('data.id');
    $this->postJson($base, ['name' => 'again', 'public_key' => COMP_KEY], ordH($this->c))->assertStatus(409)->assertJsonPath('code', 'compute.ssh_key_exists');
    $this->postJson($base, ['name' => 'secret', 'public_key' => "-----BEGIN OPENSSH PRIVATE KEY-----\nabc\n-----END OPENSSH PRIVATE KEY-----"], ordH($this->c))->assertStatus(422)->assertJsonPath('code', 'compute.ssh_key');
    expect(DB::table('compute_ssh_keys')->count())->toBe(1);
    // the same key may exist in another organisation
    $other = ordCustomer();
    $this->postJson(api("organizations/{$other['org']->id}/ssh-keys"), ['name' => 'laptop', 'public_key' => COMP_KEY], ordH($other))->assertCreated();
    $this->getJson($base, ordH($this->c))->assertOk()->assertJsonCount(1, 'data');
    $this->deleteJson("{$base}/{$id}", [], ordH($this->c))->assertNoContent();
    $this->getJson($base, ordH($this->c))->assertOk()->assertJsonCount(0, 'data');
});

it('checks the server details when the item is added to the cart and again at checkout', function () {
    $plan = ordPlan('vps', 'vps-2');
    $add = fn (array $compute, array $extra = []) => $this->postJson(api('cart/items'), ['kind' => 'service', 'plan_id' => $plan, 'cycle' => 'monthly', 'config' => ['location' => 'sin', 'compute' => $compute]] + $extra, ordH($this->c));
    $codes = fn ($r) => collect($r->json('issues'))->pluck('code')->all();

    expect($codes($add(['hostname' => '-bad-', 'os_template_id' => $this->os])->assertStatus(422)))->toContain('compute.hostname');
    expect($codes($add(['hostname' => 'ok-name'])->assertStatus(422)))->toContain('compute.os');
    expect($codes($add(['hostname' => 'ok-name', 'os_template_id' => compOs(compAccount('hetzner_cloud'))])->assertStatus(422)))->toContain('compute.os');
    expect($codes($add(['hostname' => 'ok-name', 'os_template_id' => $this->os], ['quantity' => 2])->assertStatus(422)))->toContain('compute.quantity');
    $foreign = compSshKey(ordCustomer());
    expect($codes($add(['hostname' => 'ok-name', 'os_template_id' => $this->os, 'ssh_key_ids' => [$foreign]])->assertStatus(422)))->toContain('compute.ssh_keys');
    $tiny = compOs($this->account, ['min_disk_gb' => 500]);
    expect($codes($add(['hostname' => 'ok-name', 'os_template_id' => $tiny])->assertStatus(422)))->toContain('compute.os_disk');
    $mine = compSshKey($this->c);
    $add(['hostname' => 'Ok-Name', 'os_template_id' => $this->os, 'ssh_key_ids' => [$mine]])->assertCreated(); // names are stored lower case, as they become DNS labels
    expect(DB::table('cart_items')->latest('created_at')->first()->config)->toContain('"ok-name"');
});

it('lists the images and keys a plan can be ordered with, and nothing from other accounts', function () {
    compSshKey($this->c);
    compOs(compAccount('hetzner_cloud'));
    compOs($this->account, ['active' => false, 'name' => 'Retired image']);
    $r = $this->getJson(api("organizations/{$this->c['org']->id}/compute/options?plan_id=".ordPlan('vps', 'vps-2')), ordH($this->c))->assertOk();
    expect(collect($r->json('data.os_templates'))->pluck('id')->all())->toBe([$this->os])->and($r->json('data.ssh_keys'))->toHaveCount(1)->and($r->getContent())->not->toContain('Retired image');
});

it('lets staff manage profiles and accounts but refuses unknown adapters, private endpoints and incomplete credentials', function () {
    $admin = ordStaff('super-admin');
    $this->postJson(api('staff/compute/accounts'), ['adapter' => 'proxmox', 'label' => 'x', 'endpoint' => 'pve9.example.test:8006', 'credentials' => ['token_id' => 'a@pam!b']], $admin['h'])->assertStatus(422);
    $this->postJson(api('staff/compute/accounts'), ['adapter' => 'cpanel', 'label' => 'x', 'credentials' => ['a' => 'b']], $admin['h'])->assertStatus(422);
    config(['nelsis.compute.allow_private_hosts' => false]);
    $this->postJson(api('staff/compute/accounts'), ['adapter' => 'proxmox', 'label' => 'x', 'endpoint' => '10.1.2.3:8006', 'credentials' => ['token_id' => 'a@pam!b', 'token_secret' => 's']], $admin['h'])->assertStatus(422);
    config(['nelsis.compute.allow_private_hosts' => true]);

    $plan = ordPlan('vps', 'vps-4');
    $body = ['plan_id' => $plan, 'provider_account_id' => $this->account->id, 'kind' => 'vps', 'spec' => ['plan' => 'cx32', 'vcpu' => 4, 'ram_mb' => 8192, 'disk_gb' => 80]];
    $this->postJson(api('staff/compute/profiles'), $body, $admin['h'])->assertSuccessful();
    expect(DB::table('compute_profiles')->where('plan_id', $plan)->count())->toBe(1);
    $this->getJson(api('staff/compute/matrix'), $admin['h'])->assertOk()->assertJsonPath('data.providers.hetzner_cloud.gpu', false)->assertJsonPath('data.providers.proxmox.gpu', true)->assertJsonPath('data.providers.virtualizor.reinstall', false);
});

it('makes a real hardware order a deliberate act: dry run by default, confirmation and idempotency for the real thing', function () {
    ComputeFactory::fake(null);
    $robot = compAccount('hetzner_robot', ['endpoint' => null, 'credentials' => ['username' => 'u', 'password' => 'p']]);
    $admin = ordStaff('super-admin');
    $url = api("staff/compute/accounts/{$robot->id}/orders");
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['transaction' => ['id' => 'B20261220-1', 'status' => 'ready']], 200)]);

    // a dry run sends test=true
    $this->postJson($url, ['product_id' => 'AX41-NVMe', 'test' => true], $admin['h'])->assertStatus(201)->assertJsonPath('data.status', 'succeeded');
    Http::assertSent(fn (Request $q) => str_contains($q->url(), '/order/server/transaction') && ($q->data()['test'] ?? null) === 'true');

    // a real order needs the key and the product typed back
    $this->postJson($url, ['product_id' => 'AX41-NVMe', 'test' => false], $admin['h'])->assertStatus(422);
    $this->postJson($url, ['product_id' => 'AX41-NVMe', 'test' => false, 'confirm_product' => 'AX41-NVMe'], $admin['h'])->assertStatus(422)->assertJsonPath('code', 'confirmation_required');
    Http::assertSentCount(1);

    $h = $admin['h'] + ['Idempotency-Key' => 'order-ax41-000000001'];
    $this->postJson($url, ['product_id' => 'AX41-NVMe', 'test' => false, 'confirm_product' => 'AX41-NVMe'], $h)->assertStatus(201);
    $admin = ordStaff('super-admin');
    $this->postJson($url, ['product_id' => 'AX41-NVMe', 'test' => false, 'confirm_product' => 'AX41-NVMe'], $admin['h'] + ['Idempotency-Key' => 'order-ax41-000000001'])->assertOk();
    Http::assertSentCount(2); // the replay did not order again
    expect(DB::table('compute_operations')->where('action', 'order_server')->count())->toBe(1);

    // an order whose outcome is unknown is never repeated automatically
    Http::swap(new Factory);
    Http::fake(['*' => Http::response('', 503)]);
    $admin = ordStaff('super-admin');
    $r = $this->postJson($url, ['product_id' => 'AX52', 'test' => false, 'confirm_product' => 'AX52'], $admin['h'] + ['Idempotency-Key' => 'order-ax52-000000002'])->assertOk();
    expect($r->json('data.status'))->toBe('failed')->and($r->json('data.error_kind'))->toBe('ambiguous');
    Http::assertSentCount(1);

    // not available for other providers
    $this->postJson(api("staff/compute/accounts/{$this->account->id}/orders"), ['product_id' => 'x', 'test' => true], ordStaff('super-admin')['h'])->assertStatus(422);
});

it('shows the order wizard what a server plan offers before sign-in, without anything private', function () {
    compSshKey($this->c);
    $plan = ordPlan('vps', 'vps-2');
    $r = $this->getJson(api("compute/plans/{$plan}/options"), ordGuest())->assertOk();
    expect(collect($r->json('data.os_templates'))->pluck('id')->all())->toBe([$this->os])->and($r->json('data.specs.vcpu'))->toBe(2)->and($r->json('data'))->not->toHaveKey('ssh_keys');
    expect($r->getContent())->not->toContain('provider_account')->and($r->getContent())->not->toContain('pve.example.test');
    $this->getJson(api('compute/plans/'.ordPlan('vps', 'vps-4').'/options'), ordGuest())->assertNotFound();
    $this->getJson(api('compute/plans/not-a-plan/options'), ordGuest())->assertNotFound();
});
