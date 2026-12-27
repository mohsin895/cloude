<?php

declare(strict_types=1);

use App\Modules\Domains\Notifications\ExpiryReminder;
use App\Modules\Domains\Registrar\RegistrarFactory;
use App\Modules\Domains\Services\DomainReminders;
use Carbon\CarbonImmutable;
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
    ['account' => $this->account, 'fake' => $this->reg] = domRegistrar(['.com']);
    $this->org = $this->c['org']->id;
});

afterEach(fn () => RegistrarFactory::flush());

function domUrl(string $org, string $id, string $path = ''): string
{
    return api("organizations/{$org}/domains/{$id}{$path}");
}

function domIdem(array $c): array
{
    return ordH($c, ['Idempotency-Key' => Str::random(32)]);
}

it('changes name servers only after the registrar shows them, and never accepts a bad host', function () {
    $d = domActive($this->c, $this->reg);
    $url = domUrl($this->org, $d->id, '/nameservers');

    $this->putJson($url, ['nameservers' => ['ns1.example.com']], domIdem($this->c))->assertStatus(422);
    $this->putJson($url, ['nameservers' => ['ns1.'.$d->fqdn, 'ns2.'.$d->fqdn]], domIdem($this->c))->assertStatus(422); // glue needed: refused
    $this->putJson($url, ['nameservers' => ['bad host', 'ns2.example.com']], domIdem($this->c))->assertStatus(422);

    $res = $this->putJson($url, ['nameservers' => ['NS1.Example.com', 'ns2.example.net']], domIdem($this->c))->assertStatus(202);
    expect($res->json('data.action'))->toBe('set_nameservers');
    domTick(2);
    expect(domOp($d->fqdn, 'set_nameservers')->status)->toBe('succeeded')->and($this->reg->domains[$d->fqdn]['ns'])->toBe(['ns1.example.com', 'ns2.example.net'])
        ->and(json_decode((string) domRow($d->fqdn)->nameservers, true))->toBe(['ns1.example.com', 'ns2.example.net']);
});

it('toggles lock, privacy and DNSSEC at the registrar and reflects the registrar state', function () {
    $d = domActive($this->c, $this->reg);

    $this->putJson(domUrl($this->org, $d->id, '/privacy'), ['privacy' => true], domIdem($this->c))->assertStatus(202);
    $this->putJson(domUrl($this->org, $d->id, '/dnssec'), ['enabled' => true], domIdem($this->c))->assertStatus(202);
    $this->putJson(domUrl($this->org, $d->id, '/lock'), ['locked' => false], domIdem($this->c))->assertStatus(202);
    domTick(3);

    $row = domRow($d->fqdn);
    expect($this->reg->domains[$d->fqdn]['privacy'])->toBeTrue()->and($this->reg->domains[$d->fqdn]['dnssec'])->toBeTrue()->and($this->reg->domains[$d->fqdn]['locked'])->toBeFalse()
        ->and((bool) $row->privacy)->toBeTrue()->and((bool) $row->dnssec)->toBeTrue()->and((bool) $row->locked)->toBeFalse();

    $show = $this->getJson(api("organizations/{$this->org}/domains/{$d->id}"), ordH($this->c))->assertOk()->json('data');
    expect($show['registrar_connected'])->toBeTrue()->and($show['capabilities']['dnssec'])->toBeTrue()->and($show['dnssec'])->toBeTrue();
});

it('says plainly when the registrar integration cannot do something, and when the domain is not automated', function () {
    ['fake' => $none] = domRegistrar(['.net'], ['dnssec' => false]);
    $d = domActive($this->c, $this->reg);
    DB::table('tlds')->where('tld', '.com')->update(['dnssec_supported' => false]);
    RegistrarFactory::fake($this->account->id, new FakeRegistrar(['dnssec' => false]));
    $this->putJson(domUrl($this->org, $d->id, '/dnssec'), ['enabled' => true], domIdem($this->c))->assertStatus(422)->assertJsonPath('code', 'domain.unsupported');
    expect($none->calls)->toBe([]);

    DB::table('domains')->where('id', $d->id)->update(['registrar_account_id' => null]);
    $this->putJson(domUrl($this->org, $d->id, '/lock'), ['locked' => true], domIdem($this->c))->assertStatus(409)->assertJsonPath('code', 'domain.registrar_unavailable');
});

it('limits domain changes to the owning organisation, to roles that manage domains, and to idempotent requests', function () {
    $d = domActive($this->c, $this->reg);
    $other = ordCustomer();

    $this->putJson(domUrl($other['org']->id, $d->id, '/lock'), ['locked' => false], domIdem($other))->assertNotFound();
    $this->getJson(domUrl($other['org']->id, $d->id, '/operations'), ordH($other))->assertNotFound();
    $this->putJson(domUrl($this->org, $d->id, '/lock'), ['locked' => false], ordH($this->c))->assertStatus(428); // Idempotency-Key is required
    $this->getJson(domUrl($this->org, $d->id, '/operations'), ordH($this->c))->assertOk();
    $this->getJson(api('staff/domains/domains'), ordH($this->c))->assertForbidden(); // customers have no staff console
    expect($this->reg->count('setLock'))->toBe(0);

    // Replaying the same Idempotency-Key does not queue a second change.
    $h = domIdem($this->c);
    $this->putJson(domUrl($this->org, $d->id, '/lock'), ['locked' => false], $h)->assertStatus(202);
    $this->putJson(domUrl($this->org, $d->id, '/lock'), ['locked' => false], $h)->assertStatus(202);
    expect(DB::table('domain_operations')->where(['domain_id' => $d->id, 'action' => 'set_lock'])->count())->toBe(1);
});

it('sends the authorization code through the registrar and blocks transfers away during the 60-day lock', function () {
    $d = domActive($this->c, $this->reg);
    $this->postJson(domUrl($this->org, $d->id, '/transfer-out'), [], domIdem($this->c))->assertStatus(409)->assertJsonPath('code', 'domain.transfer_blocked');
    expect($this->reg->count('authorizeTransferOut'))->toBe(0);

    DB::table('domains')->where('id', $d->id)->update(['registered_at' => now()->subDays(90)]);
    $res = $this->postJson(domUrl($this->org, $d->id, '/transfer-out'), [], domIdem($this->c))->assertStatus(202);
    domTick(2);
    expect($this->reg->count('authorizeTransferOut'))->toBe(1)->and(domOp($d->fqdn, 'authorize_transfer_out')->status)->toBe('succeeded')
        ->and(json_encode($res->json()))->not->toContain('auth_code')->and((string) DB::table('domain_operations')->where('fqdn', $d->fqdn)->value('result'))->not->toMatch('/[A-Z0-9]{8,}-CODE/');
});

it('records a registrant change for staff instead of pretending it was applied', function () {
    $d = domActive($this->c, $this->reg);
    $body = ['role' => 'registrant', 'first_name' => 'Nusrat', 'last_name' => 'Jahan', 'organization' => 'Jahan Foods', 'email' => 'nusrat@example.com', 'phone' => '+8801711000001',
        'line1' => 'House 9, Road 1', 'city' => 'Dhaka', 'postal_code' => '1207', 'country_code' => 'BD'];
    $before = (string) DB::table('domain_contacts')->where(['domain_id' => $d->id, 'role' => 'registrant'])->value('email');

    $this->putJson(domUrl($this->org, $d->id, '/contacts'), ['phone' => 'abc'] + $body, domIdem($this->c))->assertStatus(422);
    $res = $this->putJson(domUrl($this->org, $d->id, '/contacts'), $body, domIdem($this->c))->assertStatus(202);
    expect($res->json('data.status'))->toBe('needs_review')->and((string) DB::table('domain_contacts')->where(['domain_id' => $d->id, 'role' => 'registrant'])->value('email'))->toBe($before);
    $this->putJson(domUrl($this->org, $d->id, '/contacts'), $body, domIdem($this->c))->assertStatus(409);

    $staff = ordStaff('support')['h'];
    $this->postJson(api("staff/domains/operations/{$res->json('data.id')}/apply-contact"), [], $staff)->assertOk()->assertJsonPath('data.status', 'succeeded');
    expect((string) DB::table('domain_contacts')->where(['domain_id' => $d->id, 'role' => 'registrant'])->value('email'))->toBe('nusrat@example.com');
    // A registrant change starts a new transfer lock.
    DB::table('domains')->where('id', $d->id)->update(['registered_at' => now()->subDays(200)]);
    $this->postJson(domUrl($this->org, $d->id, '/transfer-out'), [], domIdem($this->c))->assertStatus(409)->assertJsonPath('code', 'domain.transfer_blocked');
});

it('runs bulk changes per domain and reports each result, skipping what is not theirs', function () {
    $a = domActive($this->c, $this->reg, 'one-bulk.com');
    $b = domActive($this->c, $this->reg, 'two-bulk.com');
    $foreign = ordCustomer();
    $this->reg->readsUntilVisible = 0;
    domOrder($foreign, ['kind' => 'domain_register', 'domain' => 'not-yours.com', 'years' => 1]);
    domTick(2);
    $x = domRow('not-yours.com');

    $res = $this->postJson(api("organizations/{$this->org}/domains/bulk"), ['action' => 'lock', 'domain_ids' => [$a->id, $b->id, $x->id]], domIdem($this->c))->assertStatus(202);
    $by = collect($res->json('data.results'))->keyBy('domain_id');
    expect($by[$a->id]['status'])->toBe('queued')->and($by[$b->id]['status'])->toBe('queued')->and($by[$x->id]['status'])->toBe('skipped')->and($res->json('data.queued'))->toBe(2);
    domTick(2);
    $show = $this->getJson(api("organizations/{$this->org}/domains/bulk/{$res->json('data.batch_id')}"), ordH($this->c))->assertOk()->json('data');
    expect($show['counts'])->toBe(['succeeded' => 2]);

    $this->postJson(api("organizations/{$this->org}/domains/bulk"), ['action' => 'auto_renew_off', 'domain_ids' => [$a->id, $b->id]], domIdem($this->c))->assertStatus(202);
    expect((bool) domRow('one-bulk.com')->auto_renew)->toBeFalse();
    $this->postJson(api("organizations/{$this->org}/domains/bulk"), ['action' => 'explode', 'domain_ids' => [$a->id]], domIdem($this->c))->assertStatus(422);
    $this->postJson(api("organizations/{$this->org}/domains/bulk"), ['action' => 'lock', 'domain_ids' => array_fill(0, 101, $a->id)], domIdem($this->c))->assertStatus(422);
});

it('sends expiry reminders once per threshold and again after a renewal changes the expiry', function () {
    $d = domActive($this->c, $this->reg);
    DB::table('domains')->where('id', $d->id)->update(['expires_at' => now()->addDays(29)->addHour()]);
    $svc = app(DomainReminders::class);

    expect($svc->run())->toBe(1)->and($svc->run())->toBe(0);
    Notification::assertSentTo($this->c['user'], ExpiryReminder::class, 1);

    $this->travel(16)->days();
    expect($svc->run())->toBe(1); // the 14-day threshold
    DB::table('domains')->where('id', $d->id)->update(['expires_at' => now()->addYear()]);
    expect($svc->run())->toBe(0);
    DB::table('domains')->where('id', $d->id)->update(['expires_at' => now()->addDays(5)]);
    expect($svc->run())->toBe(1);
    expect(DB::table('domain_reminders')->where('domain_id', $d->id)->count())->toBe(3);
});

it('treats registrar webhooks as hints: wrong secrets do nothing, valid ones trigger a fresh read', function () {
    $d = domActive($this->c, $this->reg);
    $secret = ((array) $this->account->refresh()->credentials)['webhook_secret'];
    $this->reg->domains[$d->fqdn]['expires_at'] = now()->addYears(3)->toIso8601String();
    $payload = ['event' => 'domain.renew', 'id' => 'evt-1', 'name' => $d->fqdn, 'expires_at' => '2099-01-01'];

    $this->postJson(api("webhooks/domains/{$this->account->id}/wrong-secret"), $payload)->assertNotFound();
    $this->postJson(api('webhooks/domains/'.str_repeat('0', 26).'/'.$secret), $payload)->assertNotFound();
    expect(DB::table('domain_webhook_events')->count())->toBe(0);

    $this->postJson(api("webhooks/domains/{$this->account->id}/{$secret}"), $payload)->assertStatus(202);
    $this->postJson(api("webhooks/domains/{$this->account->id}/{$secret}"), $payload)->assertStatus(202)->assertJsonPath('data.duplicate', true);
    domTick(2);
    $expires = CarbonImmutable::parse(domRow($d->fqdn)->expires_at);
    expect(DB::table('domain_webhook_events')->count())->toBe(1)->and($expires->year)->not->toBe(2099)->and($expires->gt(now()->addYears(2)))->toBeTrue(); // the registrar's date, not the payload's
    $this->postJson(api("webhooks/domains/{$this->account->id}/{$secret}"), ['event' => 'x', 'id' => 'evt-2', 'name' => 'nobody.com'])->assertStatus(202);
    expect(DB::table('domain_webhook_events')->where('dedupe_key', 'evt-2')->value('status'))->toBe('ignored');
});

it('syncs stale domains from the registrar and marks lapsed ones from the registrar state, not the calendar', function () {
    $d = domActive($this->c, $this->reg);
    DB::table('domains')->where('id', $d->id)->update(['registrar_synced_at' => now()->subDays(3), 'expires_at' => now()->subDay()]);
    $this->artisan('nelsis:domains:sync')->assertSuccessful();
    domTick(1);
    $row = domRow($d->fqdn);
    expect($row->status)->toBe('active')->and(CarbonImmutable::parse($row->expires_at)->isFuture())->toBeTrue()->and($row->registrar_synced_at)->not->toBeNull();
});
