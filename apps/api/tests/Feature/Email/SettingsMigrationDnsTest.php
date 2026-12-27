<?php

declare(strict_types=1);

use App\Modules\EmailServices\Mailbox\MailboxFactory;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

beforeEach(function () {
    Notification::fake();
    $this->seed(DemoContentSeeder::class);
    foreach (['auth', 'cart', 'checkout', 'payments'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }
    config(['nelsis.compute.allow_private_hosts' => true]); // no real DNS in tests; the guard has its own test below
    $this->c = ordCustomer();
    $this->env = mailEnv($this->c);
    $this->fake = $this->env['fake'];
    $this->d = mailActiveDomain($this->c, $this->env);
    $r = mailPost($this->c, "domains/{$this->d->id}/mailboxes", ['local_part' => 'info', 'password' => 'Correct-Horse-Battery-9'])->assertStatus(202);
    mailTick(2);
    $this->box = DB::table('mailboxes')->where('id', $r->json('data.mailbox_id'))->first();
});

afterEach(fn () => MailboxFactory::flush());

function mailZone(object $d): string
{
    $id = strtolower((string) Str::ulid());
    DB::table('dns_zones')->insert(['id' => $id, 'organization_id' => $d->organization_id, 'name' => $d->domain, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function mailRec(string $zone, string $type, string $name, string $content, ?int $priority = null): void
{
    DB::table('dns_records')->insert(['id' => strtolower((string) Str::ulid()), 'dns_zone_id' => $zone, 'type' => $type, 'name' => $name, 'content' => $content, 'ttl' => 3600, 'priority' => $priority, 'created_at' => now(), 'updated_at' => now()]);
}

it('applies spam and anti-phishing settings to every mailbox and the sender lists', function () {
    mailPut($this->c, "domains/{$this->d->id}/spam", ['spam_level' => 'strict', 'phishing_protection' => true, 'allow_senders' => ['Partner@Good.test'], 'block_senders' => ['spam-domain.test']])->assertStatus(202);
    mailTick(2);
    expect($this->fake->mailboxes['info@rahman-traders.test']['spam'])->toBe('4,8')
        ->and($this->fake->lists['rahman-traders.test']['wl'])->toBe(['partner@good.test'])->and($this->fake->lists['rahman-traders.test']['bl'])->toBe(['spam-domain.test']);
    $s = mailGet($this->c, "domains/{$this->d->id}")->json('data.spam');
    expect($s['spam_level'])->toBe('strict')->and($s['reject_score'])->toBe(8);
});

it('rejects a sender on both lists and malformed entries', function () {
    mailPut($this->c, "domains/{$this->d->id}/spam", ['spam_level' => 'balanced', 'phishing_protection' => true, 'allow_senders' => ['a@x.test'], 'block_senders' => ['A@x.test']])->assertStatus(422);
    mailPut($this->c, "domains/{$this->d->id}/spam", ['spam_level' => 'balanced', 'phishing_protection' => true, 'block_senders' => ['not an address']])->assertStatus(422);
    mailPut($this->c, "domains/{$this->d->id}/spam", ['spam_level' => 'extreme', 'phishing_protection' => true])->assertStatus(422);
});

it('lists quarantined mail read live from the platform', function () {
    $this->fake->quarantine = [['id' => 'q1', 'from' => 'phish@evil.test', 'subject' => 'Verify your account', 'score' => 17.5, 'created_at' => null]];
    $r = mailGet($this->c, "domains/{$this->d->id}/quarantine")->assertOk();
    expect($r->json('data.0.from'))->toBe('phish@evil.test')->and($r->json('meta.available'))->toBeTrue();
});

it('starts a migration, keeps the source password out of storage, and removes it again', function () {
    $src = ['host' => 'imap.old-host.test', 'port' => 993, 'user' => 'info@old-host.test', 'password' => 'Old-Host-Secret-55!', 'encryption' => 'ssl', 'interval_minutes' => 30];
    $r = mailPost($this->c, "mailboxes/{$this->box->id}/migrations", $src)->assertStatus(202);
    mailTick(2);
    $job = array_values($this->fake->jobs)[0];
    expect($job['spec']['password'])->toBe('Old-Host-Secret-55!')->and($job['spec']['host'])->toBe('imap.old-host.test');
    foreach (['mail_operations', 'mail_operation_logs', 'mail_migrations', 'audit_logs'] as $t) {
        expect(json_encode(DB::table($t)->get()))->not->toContain('Old-Host-Secret-55!', $t);
    }
    $m = mailGet($this->c, "mailboxes/{$this->box->id}")->json('data.migrations.0');
    expect($m['source_host'])->toBe('imap.old-host.test')->and(array_keys($m))->not->toContain('password');
    mailPost($this->c, "mailboxes/{$this->box->id}/migrations", $src)->assertStatus(409); // one at a time
    $this->deleteJson(mailUrl($this->c, "mailboxes/{$this->box->id}/migrations/{$m['id']}"), [], ordH($this->c, ['Idempotency-Key' => (string) Str::uuid()]))->assertStatus(202);
    mailTick(2);
    expect($this->fake->jobs)->toBe([]);
});

it('refuses plain-text ports and private migration sources', function () {
    $src = ['host' => 'imap.old-host.test', 'port' => 110, 'user' => 'u', 'password' => 'p-Secret-123456', 'encryption' => 'ssl'];
    mailPost($this->c, "mailboxes/{$this->box->id}/migrations", $src)->assertStatus(422);
    config(['nelsis.compute.allow_private_hosts' => false]);
    foreach (['127.0.0.1', '10.0.0.5', '169.254.169.254'] as $host) {
        mailPost($this->c, "mailboxes/{$this->box->id}/migrations", ['host' => $host, 'port' => 993] + $src)->assertStatus(422);
    }
    expect($this->fake->jobs)->toBe([]);
});

it('external MX mode removes the MX records from the plan and reports MX as external', function () {
    mailPut($this->c, "domains/{$this->d->id}/mx-mode", ['mode' => 'external'])->assertOk();
    $r = mailGet($this->c, "domains/{$this->d->id}")->json('data');
    expect(collect($r['dns']['records'])->where('purpose', 'mx')->count())->toBe(0);
    $check = mailPost($this->c, "domains/{$this->d->id}/check")->json('data.checks.mx.status');
    expect($check)->toBe('external');
});

it('publishes the records into a DNS zone we host, merging SPF and never replacing silently', function () {
    $zone = mailZone($this->d);
    mailRec($zone, 'TXT', '@', 'v=spf1 include:_spf.google.com ~all');
    mailRec($zone, 'MX', '@', 'aspmx.l.google.com.', 1);
    mailRec($zone, 'TXT', '_dmarc', 'v=DMARC1; p=reject');
    $r = mailPost($this->c, "domains/{$this->d->id}/dns/publish", ['include_mx' => true])->assertOk();
    $by = collect($r->json('data.result'))->keyBy('key');
    expect($by['spf']['action'])->toBe('conflict')->and($by['dmarc']['action'])->toBe('conflict')->and($by['mx0']['action'])->toBe('conflict')
        ->and($by['dkim']['action'])->toBe('created');
    // nothing the customer had was touched
    expect(DB::table('dns_records')->where(['dns_zone_id' => $zone, 'name' => '@', 'type' => 'MX'])->pluck('content')->all())->toBe(['aspmx.l.google.com.'])
        ->and(DB::table('dns_records')->where(['dns_zone_id' => $zone, 'name' => '@', 'type' => 'TXT'])->pluck('content')->all())->toBe(['v=spf1 include:_spf.google.com ~all']);
});

it('replaces on explicit request, saves the old MX set, and can put it back', function () {
    $zone = mailZone($this->d);
    mailRec($zone, 'TXT', '@', 'v=spf1 include:_spf.google.com ~all');
    mailRec($zone, 'MX', '@', 'aspmx.l.google.com.', 1);
    mailPost($this->c, "domains/{$this->d->id}/dns/publish", ['include_mx' => true, 'replace' => true])->assertOk();
    $spf = DB::table('dns_records')->where(['dns_zone_id' => $zone, 'name' => '@', 'type' => 'TXT'])->pluck('content')->all();
    expect($spf)->toHaveCount(1)->and($spf[0])->toContain('include:_spf.google.com')->and($spf[0])->toContain('include:spf.platform-test.net');
    expect(DB::table('dns_records')->where(['dns_zone_id' => $zone, 'name' => '@', 'type' => 'MX'])->pluck('content')->all())->toBe(['mx1.platform-test.net']);
    mailPost($this->c, "domains/{$this->d->id}/dns/restore-mx")->assertOk()->assertJsonPath('data.restored', 1);
    expect(DB::table('dns_records')->where(['dns_zone_id' => $zone, 'name' => '@', 'type' => 'MX'])->pluck('content')->all())->toBe(['aspmx.l.google.com.']);
});

it('says plainly when the DNS is not hosted with us', function () {
    mailPost($this->c, "domains/{$this->d->id}/dns/publish")->assertStatus(409)->assertJsonPath('code', 'email.dns_not_hosted');
});

it('lets only DNS managers publish', function () {
    $mem = test()->addMember($this->c['org'], 'technical');
    $tc = ['user' => $mem, 'org' => $this->c['org'], 'token' => test()->signIn($mem)];
    mailZone($this->d);
    mailPost($tc, "domains/{$this->d->id}/dns/publish")->assertOk(); // technical has domains.manage
});

it('builds the setup steps from real state', function () {
    $steps = mailGet($this->c, "domains/{$this->d->id}")->json('data.steps');
    $by = collect($steps)->keyBy('key');
    expect($by['ownership']['status'])->toBe('done')->and($by['mailboxes']['status'])->toBe('done')->and($by['spf']['status'])->toBe('done')->and($by['dkim']['status'])->toBe('done');
    $this->env['dns']->mx = [];
    mailPost($this->c, "domains/{$this->d->id}/check")->assertOk();
    $by = collect(mailGet($this->c, "domains/{$this->d->id}")->json('data.steps'))->keyBy('key');
    expect($by['mx']['status'])->not->toBe('done');
});
