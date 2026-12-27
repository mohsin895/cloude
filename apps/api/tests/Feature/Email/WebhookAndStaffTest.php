<?php

declare(strict_types=1);

use App\Modules\EmailServices\Mailbox\MailboxFactory;
use App\Modules\EmailServices\Mailbox\MailException;
use App\Modules\EmailServices\Transactional\TransactionalFactory;
use App\Modules\Providers\Models\Provider;
use App\Modules\Providers\Models\ProviderAccount;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

const PM_SECRET = 'whsec-email-test-aaaaaaaaaaaaaaaaaaaaaaaa';

beforeEach(function () {
    Notification::fake();
    $this->seed(DemoContentSeeder::class);
    foreach (['auth', 'cart', 'checkout', 'payments'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }
    $pm = Provider::query()->updateOrCreate(['adapter' => 'postmark'], ['name' => 'Postmark', 'type' => 'transactional_email', 'status' => 'active']);
    $this->pm = ProviderAccount::query()->create(['provider_id' => $pm->id, 'label' => 'Postmark main', 'status' => 'active', 'credentials' => ['server_token' => 'SRV-secret-1', 'webhook_secret' => PM_SECRET],
        'settings' => ['from_address' => 'no-reply@nelsis.test'], 'requests_per_minute' => 6000]);
    DB::table('transactional_messages')->insert(['id' => strtolower((string) Str::ulid()), 'provider_account_id' => $this->pm->id, 'category' => 'invoice', 'to_address' => 'bob@client.test', 'from_address' => 'no-reply@nelsis.test',
        'subject' => 'Invoice', 'status' => 'accepted', 'provider_message_id' => 'msg-1', 'created_at' => now(), 'updated_at' => now()]);
});

afterEach(function () {
    MailboxFactory::flush();
    TransactionalFactory::flush();
});

function pmHook(string $account, string $secret, array $payload)
{
    return test()->postJson(api("webhooks/email/$account/$secret"), $payload, ORD_SITE);
}

it('records a delivery event and moves the message to delivered', function () {
    pmHook($this->pm->id, PM_SECRET, ['RecordType' => 'Delivery', 'ID' => 'e1', 'MessageID' => 'msg-1', 'Recipient' => 'bob@client.test', 'DeliveredAt' => '2026-12-21T10:00:00Z'])->assertStatus(202)->assertJsonPath('data.status', 'processed');
    expect(DB::table('transactional_messages')->where('provider_message_id', 'msg-1')->value('status'))->toBe('delivered');
});

it('a hard bounce suppresses the recipient, and a late delivery event does not undo it', function () {
    pmHook($this->pm->id, PM_SECRET, ['RecordType' => 'Bounce', 'ID' => 77, 'MessageID' => 'msg-1', 'Email' => 'bob@client.test', 'Type' => 'HardBounce', 'Description' => 'Mailbox does not exist'])->assertStatus(202);
    pmHook($this->pm->id, PM_SECRET, ['RecordType' => 'Delivery', 'ID' => 'late', 'MessageID' => 'msg-1', 'Recipient' => 'bob@client.test'])->assertStatus(202);
    expect(DB::table('transactional_messages')->where('provider_message_id', 'msg-1')->value('status'))->toBe('bounced')
        ->and(DB::table('mail_suppressions')->where('address', 'bob@client.test')->value('reason'))->toBe('bounce');
});

it('a soft bounce does not suppress; a spam complaint does', function () {
    pmHook($this->pm->id, PM_SECRET, ['RecordType' => 'Bounce', 'ID' => 1, 'MessageID' => 'msg-1', 'Email' => 'soft@client.test', 'Type' => 'SoftBounce'])->assertStatus(202);
    expect(DB::table('mail_suppressions')->where('address', 'soft@client.test')->exists())->toBeFalse();
    pmHook($this->pm->id, PM_SECRET, ['RecordType' => 'SpamComplaint', 'ID' => 2, 'MessageID' => 'msg-1', 'Email' => 'angry@client.test'])->assertStatus(202);
    expect(DB::table('mail_suppressions')->where('address', 'angry@client.test')->value('reason'))->toBe('complaint');
});

it('de-duplicates a repeated event and ignores event types it does not use', function () {
    $p = ['RecordType' => 'Delivery', 'ID' => 'dup', 'MessageID' => 'msg-1', 'Recipient' => 'bob@client.test'];
    pmHook($this->pm->id, PM_SECRET, $p)->assertJsonPath('data.status', 'processed');
    pmHook($this->pm->id, PM_SECRET, $p)->assertJsonPath('data.status', 'duplicate');
    pmHook($this->pm->id, PM_SECRET, ['RecordType' => 'Open', 'ID' => 'o'])->assertJsonPath('data.status', 'ignored');
    expect(DB::table('transactional_events')->count())->toBe(1);
});

it('gives the same 404 for a wrong secret, an unknown account and a mailbox-hosting account', function () {
    $a = pmHook($this->pm->id, 'wrong-secret', ['RecordType' => 'Delivery', 'ID' => 'x'])->assertNotFound()->json();
    $b = pmHook(strtolower((string) Str::ulid()), PM_SECRET, ['RecordType' => 'Delivery', 'ID' => 'x'])->assertNotFound()->json();
    expect($a['code'])->toBe($b['code'])->and($a['detail'])->toBe($b['detail']);
    $mc = Provider::query()->updateOrCreate(['adapter' => 'mailcow'], ['name' => 'Mailcow', 'type' => 'mailbox_hosting', 'status' => 'active']);
    $mcAcct = ProviderAccount::query()->create(['provider_id' => $mc->id, 'label' => 'mc', 'status' => 'active', 'credentials' => ['api_key' => 'k', 'webhook_secret' => PM_SECRET]]);
    pmHook($mcAcct->id, PM_SECRET, ['RecordType' => 'Delivery', 'ID' => 'x'])->assertNotFound();
    expect(DB::table('transactional_events')->count())->toBe(0);
});

it('a webhook can never activate or pay for anything', function () {
    $before = [DB::table('services')->count(), DB::table('payments')->count(), DB::table('orders')->count()];
    pmHook($this->pm->id, PM_SECRET, ['RecordType' => 'Delivery', 'ID' => 'p', 'MessageID' => 'msg-1', 'Recipient' => 'x@y.test', 'Status' => 'paid', 'Activate' => true])->assertStatus(202);
    expect([DB::table('services')->count(), DB::table('payments')->count(), DB::table('orders')->count()])->toBe($before);
});

// ------------------------------------------------------------------ staff console

it('keeps credentials write-only: the API lists key names, never values', function () {
    $staff = ordStaff('super-admin')['h'];
    $r = $this->postJson(api('staff/email/mailbox-accounts'), ['adapter' => 'mailcow', 'label' => 'Mailcow EU', 'endpoint' => 'https://mail.platform-test.net', 'credentials' => ['api_key' => 'API-KEY-very-secret'],
        'settings' => ['mail_host' => 'mail.platform-test.net', 'mx_hosts' => [['host' => 'mx1.platform-test.net', 'priority' => 10]], 'spf_include' => 'spf.platform-test.net']], $staff)->assertCreated();
    expect($r->json('data.credentials_set'))->toBe(['api_key'])->and(json_encode($r->json()))->not->toContain('API-KEY-very-secret');
    $list = $this->getJson(api('staff/email/mailbox-accounts'), ordStaff('super-admin')['h'])->assertOk();
    expect(json_encode($list->json()))->not->toContain('API-KEY-very-secret');
    expect(json_encode(DB::table('audit_logs')->get()))->not->toContain('API-KEY-very-secret');
});

it('requires the credential for the chosen adapter and validates settings', function () {
    $h = fn () => ordStaff('super-admin')['h'];
    $this->postJson(api('staff/email/mailbox-accounts'), ['adapter' => 'mailcow', 'label' => 'x', 'credentials' => ['nothing' => 'x']], $h())->assertStatus(422)->assertJsonPath('code', 'email.credentials');
    $this->postJson(api('staff/email/mailbox-accounts'), ['adapter' => 'postmark', 'label' => 'x', 'credentials' => ['api_key' => 'x']], $h())->assertStatus(422); // not a mailbox platform
    $this->postJson(api('staff/email/transactional-accounts'), ['adapter' => 'mailcow', 'label' => 'x', 'credentials' => ['api_key' => 'x']], $h())->assertStatus(422); // not a transactional provider
    $this->postJson(api('staff/email/mailbox-accounts'), ['adapter' => 'mailcow', 'label' => 'x', 'credentials' => ['api_key' => 'k'], 'settings' => ['mail_host' => 'not a host!!']], $h())->assertStatus(422);
});

it('keeps the two provider families apart in the console', function () {
    $mc = Provider::query()->updateOrCreate(['adapter' => 'mailcow'], ['name' => 'Mailcow', 'type' => 'mailbox_hosting', 'status' => 'active']);
    $mcA = ProviderAccount::query()->create(['provider_id' => $mc->id, 'label' => 'mc', 'status' => 'active', 'credentials' => ['api_key' => 'k']]);
    $tx = $this->getJson(api('staff/email/transactional-accounts'), ordStaff('super-admin')['h'])->assertOk()->json('data');
    $mb = $this->getJson(api('staff/email/mailbox-accounts'), ordStaff('super-admin')['h'])->assertOk()->json('data');
    expect(collect($tx)->pluck('id')->all())->toBe([$this->pm->id])->and(collect($mb)->pluck('id')->all())->toBe([$mcA->id]);
    $this->postJson(api("staff/email/transactional-accounts/{$mcA->id}/verify"), [], ordStaff('super-admin')['h'])->assertNotFound();
    $this->postJson(api("staff/email/mailbox-accounts/{$this->pm->id}/verify"), [], ordStaff('super-admin')['h'])->assertNotFound();
});

it('verify records the platform’s answer; a failing verify is shown as failed', function () {
    $mc = Provider::query()->updateOrCreate(['adapter' => 'mailcow'], ['name' => 'Mailcow', 'type' => 'mailbox_hosting', 'status' => 'active']);
    $a = ProviderAccount::query()->create(['provider_id' => $mc->id, 'label' => 'mc', 'status' => 'active', 'credentials' => ['api_key' => 'k']]);
    $fake = new FakeMailbox;
    MailboxFactory::fake($a->id, $fake);
    $r = $this->postJson(api("staff/email/mailbox-accounts/{$a->id}/verify"), [], ordStaff('super-admin')['h'])->assertOk();
    expect($r->json('data.last_check_ok'))->toBeTrue()->and($r->json('data.last_health_message'))->toContain('fake mail platform reachable');
    $fake->fail['verify'] = MailException::config('The key was refused.');
    $r = $this->postJson(api("staff/email/mailbox-accounts/{$a->id}/verify"), [], ordStaff('super-admin')['h'])->assertOk();
    expect($r->json('data.last_check_ok'))->toBeFalse()->and($r->json('data.last_health_message'))->toContain('refused');
});

it('issues a webhook URL once and does not show the secret afterwards', function () {
    $r = $this->postJson(api("staff/email/transactional-accounts/{$this->pm->id}/webhook-secret"), [], ordStaff('super-admin')['h'])->assertOk();
    $secret = last(explode('/', $r->json('data.url')));
    expect(strlen($secret))->toBeGreaterThanOrEqual(48);
    $list = $this->getJson(api('staff/email/transactional-accounts'), ordStaff('super-admin')['h'])->json();
    expect(json_encode($list))->not->toContain($secret)->and($list['data'][0]['webhook_configured'])->toBeTrue();
    pmHook($this->pm->id, PM_SECRET, ['RecordType' => 'Delivery', 'ID' => 'old'])->assertNotFound(); // the old secret stops working
});

it('sends a test message only through the chosen account and reports "accepted", not "delivered"', function () {
    $fake = new FakeTransactional('pm');
    TransactionalFactory::fake($this->pm->id, $fake);
    $r = $this->postJson(api("staff/email/transactional-accounts/{$this->pm->id}/test-send"), ['to' => 'ops@nelsis.test'], ordStaff('super-admin')['h'])->assertOk();
    expect($r->json('data.status'))->toBe('accepted')->and($r->json('data.note'))->toContain('does not prove delivery')->and($fake->sent)->toHaveCount(1);
});

it('enforces permissions: reading needs services.view, credentials need providers.manage, actions need domains.manage', function () {
    $this->getJson(api('staff/email/overview'), ordStaff('support')['h'])->assertOk();
    $this->postJson(api('staff/email/mailbox-accounts'), ['adapter' => 'mailcow', 'label' => 'x', 'credentials' => ['api_key' => 'k']], ordStaff('support')['h'])->assertForbidden();
    $this->postJson(api('staff/email/packages'), ['name' => 'x', 'mailboxes_included' => 1, 'storage_per_mailbox_mb' => 100, 'max_mailbox_quota_mb' => 100, 'storage_pool_mb' => 100], ordStaff('support')['h'])->assertForbidden();
    $this->postJson(api('staff/email/sync'), [], ordStaff('billing')['h'])->assertForbidden();
    $this->getJson(api('staff/email/overview'), ordGuest())->assertUnauthorized();
    $cust = ordCustomer();
    $this->getJson(api('staff/email/overview'), ordH($cust))->assertForbidden();
});

it('manages packages with consistent limits', function () {
    $h = fn () => ordStaff('super-admin')['h'];
    $ok = ['name' => 'Starter', 'mailboxes_included' => 3, 'domains_included' => 1, 'storage_per_mailbox_mb' => 1024, 'max_mailbox_quota_mb' => 2048, 'storage_pool_mb' => 4096, 'send_limit_per_hour' => 50];
    $id = $this->postJson(api('staff/email/packages'), $ok, $h())->assertCreated()->json('data.id');
    $this->postJson(api('staff/email/packages'), ['storage_pool_mb' => 500] + $ok, $h())->assertStatus(422); // pool smaller than one default mailbox
    $this->patchJson(api("staff/email/packages/$id"), ['mailboxes_included' => 10], $h())->assertOk()->assertJsonPath('data.mailboxes_included', 10);
    $this->patchJson(api("staff/email/packages/$id"), ['max_mailbox_quota_mb' => 512], $h())->assertStatus(422);
    $this->postJson(api('staff/email/packages'), ['plan_id' => ordPlan('business-email', 'mail-pro')] + $ok, $h())->assertStatus(422); // that plan already has one
});

it('lists a customer domain’s operations for staff and lets them retry or abandon with a note', function () {
    $c = ordCustomer();
    $env = mailEnv($c);
    $env['fake']->domains['taken.test'] = ['limits' => []];
    $d = mailActiveDomain($c, $env, 'taken.test'); // refuses: it exists on the platform and is not ours
    $op = mailOp('domain_create', $d->id);
    expect($op->status)->toBe('failed');
    $list = $this->getJson(api('staff/email/operations?status=failed'), ordStaff('support')['h'])->assertOk()->json('data');
    expect(collect($list)->pluck('id')->all())->toContain($op->id);
    $show = $this->getJson(api("staff/email/operations/{$op->id}"), ordStaff('support')['h'])->assertOk();
    expect(json_encode($show->json()))->not->toContain('password_enc');
    $this->postJson(api("staff/email/operations/{$op->id}/abandon"), ['note' => 'no'], ordStaff('support')['h'])->assertStatus(422);
    $this->postJson(api("staff/email/operations/{$op->id}/abandon"), ['note' => 'Customer will use another domain.'], ordStaff('support')['h'])->assertOk()->assertJsonPath('data.status', 'cancelled');
});

it('staff can add an address to the suppression list and remove one, both audited', function () {
    $h = fn () => ordStaff('super-admin')['h'];
    $this->postJson(api('staff/email/suppressions'), ['address' => 'Spammy@Example.test', 'note' => 'abuse report'], $h())->assertCreated();
    $row = DB::table('mail_suppressions')->where('address', 'spammy@example.test')->first();
    expect($row->reason)->toBe('manual');
    $this->deleteJson(api("staff/email/suppressions/{$row->id}"), [], $h())->assertNoContent();
    expect(DB::table('audit_logs')->whereIn('event', ['email.suppression_added', 'email.suppression_removed'])->count())->toBe(2);
});
