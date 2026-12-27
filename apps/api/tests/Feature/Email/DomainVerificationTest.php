<?php

declare(strict_types=1);

use App\Modules\EmailServices\Mailbox\MailboxFactory;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    Notification::fake();
    $this->seed(DemoContentSeeder::class);
    foreach (['auth', 'cart', 'checkout', 'payments'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }
    $this->c = ordCustomer();
    $this->env = mailEnv($this->c);
});

afterEach(fn () => MailboxFactory::flush());

it('adds a domain as pending and shows the ownership record with real values', function () {
    $r = mailPost($this->c, "services/{$this->env['service']}/domains", ['domain' => 'Acme-Shop.TEST'])->assertCreated();
    expect($r->json('data.domain'))->toBe('acme-shop.test')
        ->and($r->json('data.ownership'))->toBe('pending')
        ->and($r->json('data.verification.record.name'))->toBe('_nelsis-verify')
        ->and($r->json('data.verification.record.content'))->toStartWith('nelsis-verify=');
    expect($this->env['fake']->domains)->toBe([], 'nothing is created on the platform before ownership is proven');
});

it('does not verify when the record is missing, and a failed lookup is unknown, never ok', function () {
    $id = mailPost($this->c, "services/{$this->env['service']}/domains", ['domain' => 'acme-shop.test'])->json('data.id');
    $r = mailPost($this->c, "domains/$id/check")->assertOk();
    expect($r->json('data.checks.ownership.status'))->toBe('missing')
        ->and($r->json('data.domain.ownership'))->toBe('pending');
    $this->env['dns']->txt['_nelsis-verify.acme-shop.test'] = null;
    $r = mailPost($this->c, "domains/$id/check")->assertOk();
    expect($r->json('data.checks.ownership.status'))->toBe('unknown')->and($r->json('data.lookup_failed'))->toBeTrue()
        ->and(mailRow('acme-shop.test')->ownership_status)->toBe('pending');
});

it('verifies from the DNS record, then sets the domain up on the platform with a signing key', function () {
    $d = mailActiveDomain($this->c, $this->env);
    expect($d->ownership_status)->toBe('verified')->and($d->provider_state)->toBe('active')
        ->and($this->env['fake']->domains)->toHaveKey('rahman-traders.test')
        ->and($this->env['fake']->dkim)->toHaveKey('rahman-traders.test/nelsis')
        ->and($d->dkim_public_key)->not->toBeEmpty();
    $show = mailGet($this->c, "domains/{$d->id}")->assertOk();
    expect($show->json('data.dns.observed.spf.status'))->toBe('ok')
        ->and($show->json('data.dns.observed.dkim.status'))->toBe('ok')
        ->and($show->json('data.dns.observed.mx.status'))->toBe('ok');
});

it('rejects an SPF with +all, more than one SPF record, and a DKIM key that does not match', function () {
    $d = mailActiveDomain($this->c, $this->env);
    $dns = $this->env['dns'];
    $dns->txt['rahman-traders.test'] = ['v=spf1 +all'];
    expect(mailPost($this->c, "domains/{$d->id}/check")->json('data.checks.spf.status'))->toBe('invalid');
    $dns->txt['rahman-traders.test'] = ['v=spf1 include:spf.platform-test.net ~all', 'v=spf1 include:other.example ~all'];
    expect(mailPost($this->c, "domains/{$d->id}/check")->json('data.checks.spf.status'))->toBe('invalid');
    $dns->txt['nelsis._domainkey.rahman-traders.test'] = ['v=DKIM1; k=rsa; p=WRONGKEY'];
    expect(mailPost($this->c, "domains/{$d->id}/check")->json('data.checks.dkim.status'))->toBe('invalid');
});

it('never un-verifies a domain because a later lookup fails', function () {
    $d = mailActiveDomain($this->c, $this->env);
    $this->env['dns']->txt = [];
    mailPost($this->c, "domains/{$d->id}/check")->assertOk();
    expect(mailRow('rahman-traders.test')->ownership_status)->toBe('verified');
});

it('refuses a domain that is already set up, and one over the package limit', function () {
    mailPost($this->c, "services/{$this->env['service']}/domains", ['domain' => 'one.test'])->assertCreated();
    mailPost($this->c, "services/{$this->env['service']}/domains", ['domain' => 'one.test'])->assertStatus(409);
    foreach (['two', 'three', 'four', 'five'] as $n) {
        mailPost($this->c, "services/{$this->env['service']}/domains", ['domain' => "$n.test"])->assertCreated();
    }
    mailPost($this->c, "services/{$this->env['service']}/domains", ['domain' => 'six.test'])->assertStatus(409);
    mailPost($this->c, "services/{$this->env['service']}/domains", ['domain' => 'not a domain'])->assertStatus(422);
});

it('does not touch an existing domain on the platform that we did not create', function () {
    $this->env['fake']->domains['taken.test'] = ['limits' => []];
    $d = mailActiveDomain($this->c, $this->env, 'taken.test');
    expect($d->provider_state)->toBe('error')->and(mailOp('domain_create', $d->id)->status)->toBe('failed')
        ->and($this->env['fake']->count('createDomain'))->toBe(0);
});

it('hides other organisations’ domains', function () {
    $d = mailActiveDomain($this->c, $this->env);
    $other = ordCustomer();
    mailGet($other, "domains/{$d->id}")->assertNotFound();
    mailPost($other, "domains/{$d->id}/check")->assertNotFound();
});
