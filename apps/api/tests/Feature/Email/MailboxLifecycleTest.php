<?php

declare(strict_types=1);

use App\Modules\EmailServices\Mailbox\MailboxFactory;
use App\Modules\EmailServices\Mailbox\MailException;
use App\Modules\EmailServices\Notifications\MailboxQuotaWarning;
use App\Modules\EmailServices\Services\MailSync;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

const MAIL_PW = 'Correct-Horse-Battery-9';

beforeEach(function () {
    Notification::fake();
    $this->seed(DemoContentSeeder::class);
    foreach (['auth', 'cart', 'checkout', 'payments'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }
    $this->c = ordCustomer();
    $this->env = mailEnv($this->c);
    $this->fake = $this->env['fake'];
    $this->d = mailActiveDomain($this->c, $this->env);
});

afterEach(fn () => MailboxFactory::flush());

function mailBox(string $local = 'sales', array $extra = []): object
{
    $r = mailPost(test()->c, 'domains/'.test()->d->id.'/mailboxes', ['local_part' => $local, 'name' => 'Sales Desk', 'password' => MAIL_PW] + $extra);
    $r->assertStatus(202);
    mailTick(2);

    return DB::table('mailboxes')->where('id', $r->json('data.mailbox_id'))->first();
}

it('creates a mailbox only after the platform confirms it, and never stores or returns the password', function () {
    $this->fake->readsUntilVisible = 2;
    $r = mailPost($this->c, "domains/{$this->d->id}/mailboxes", ['local_part' => 'Sales', 'name' => 'Sales Desk', 'password' => MAIL_PW])->assertStatus(202);
    $id = $r->json('data.mailbox_id');
    expect(DB::table('mailboxes')->where('id', $id)->value('status'))->toBe('provisioning');
    mailTick(4);
    $box = DB::table('mailboxes')->where('id', $id)->first();
    expect($box->status)->toBe('active')->and($box->local_part)->toBe('sales')
        ->and($this->fake->mailboxes)->toHaveKey('sales@rahman-traders.test')
        ->and($this->fake->mailboxes['sales@rahman-traders.test']['password'])->toBe(MAIL_PW);
    // the password is nowhere in our data
    foreach (['mail_operations', 'mail_operation_logs', 'mailboxes', 'audit_logs'] as $table) {
        expect(json_encode(DB::table($table)->get()))->not->toContain(MAIL_PW, $table);
    }
    expect(json_encode(mailGet($this->c, "mailboxes/$id")->json()))->not->toContain(MAIL_PW);
    // the new mailbox got the domain's spam profile
    expect($this->fake->mailboxes['sales@rahman-traders.test']['spam'])->toBe('6,12'); // balanced, with anti-phishing's tighter reject threshold
});

it('refuses weak passwords, bad local parts and duplicates', function () {
    $p = "domains/{$this->d->id}/mailboxes";
    mailPost($this->c, $p, ['local_part' => 'sales', 'password' => 'short'])->assertStatus(422);
    mailPost($this->c, $p, ['local_part' => 'sales', 'password' => 'passwordpassword1'])->assertStatus(422);
    mailPost($this->c, $p, ['local_part' => 'sales', 'password' => 'Sales-Desk-2026-xx'])->assertStatus(422); // contains the local part
    mailPost($this->c, $p, ['local_part' => 'bad name', 'password' => MAIL_PW])->assertStatus(422);
    mailBox('sales');
    mailPost($this->c, $p, ['local_part' => 'SALES', 'password' => MAIL_PW])->assertStatus(409);
    expect(DB::table('mailboxes')->where('mail_domain_id', $this->d->id)->count())->toBe(1);
});

it('enforces mailbox count, per-mailbox maximum and the storage pool', function () {
    DB::table('email_packages')->where('plan_id', ordPlan('business-email', 'mail-pro'))->update(['mailboxes_included' => 2, 'storage_per_mailbox_mb' => 1024, 'max_mailbox_quota_mb' => 4096, 'storage_pool_mb' => 5000]);
    $p = "domains/{$this->d->id}/mailboxes";
    mailPost($this->c, $p, ['local_part' => 'a', 'password' => MAIL_PW, 'quota_mb' => 5000])->assertStatus(422)->assertJsonPath('code', 'email.quota_too_large');
    $a = mailBox('alpha', ['quota_mb' => 4096]);
    mailPost($this->c, $p, ['local_part' => 'beta', 'password' => MAIL_PW, 'quota_mb' => 2000])->assertStatus(409);    // would overshoot the pool
    mailBox('beta', ['quota_mb' => 904]);
    mailPost($this->c, $p, ['local_part' => 'gamma', 'password' => MAIL_PW, 'quota_mb' => 100])->assertStatus(409);    // third mailbox
    mailPut($this->c, "mailboxes/{$a->id}/quota", ['quota_mb' => 4200])->assertStatus(422);
});

it('suspends and reactivates a mailbox only when the platform shows it', function () {
    $b = mailBox();
    mailPost($this->c, "mailboxes/{$b->id}/suspend")->assertStatus(202);
    mailTick(2);
    expect($this->fake->mailboxes['sales@rahman-traders.test']['active'])->toBeFalse()->and(DB::table('mailboxes')->where('id', $b->id)->value('status'))->toBe('suspended');
    mailPost($this->c, "mailboxes/{$b->id}/unsuspend")->assertStatus(202);
    mailTick(2);
    expect($this->fake->mailboxes['sales@rahman-traders.test']['active'])->toBeTrue()->and(DB::table('mailboxes')->where('id', $b->id)->value('status'))->toBe('active');
});

it('changes the password through an operation and wipes the stored secret', function () {
    $b = mailBox();
    $new = 'Another-Strong-Pass-77';
    mailPut($this->c, "mailboxes/{$b->id}/password", ['password' => $new, 'force_password_change' => true])->assertStatus(202);
    mailTick(2);
    expect($this->fake->mailboxes['sales@rahman-traders.test']['password'])->toBe($new)->and($this->fake->mailboxes['sales@rahman-traders.test']['force'])->toBeTrue();
    expect(json_encode(DB::table('mail_operations')->get()))->not->toContain($new)->and(DB::table('mail_operations')->where('action', 'mailbox_password')->value('params'))->not->toContain('password_enc');
    expect(DB::table('mailboxes')->where('id', $b->id)->value('password_changed_at'))->not->toBeNull();
});

it('changes the quota and confirms it from the platform', function () {
    $b = mailBox();
    mailPut($this->c, "mailboxes/{$b->id}/quota", ['quota_mb' => 7000])->assertStatus(202);
    mailTick(2);
    expect($this->fake->mailboxes['sales@rahman-traders.test']['quota_mb'])->toBe(7000)->and((int) DB::table('mailboxes')->where('id', $b->id)->value('quota_mb'))->toBe(7000);
});

it('deletes a mailbox only with the address typed to confirm', function () {
    $b = mailBox();
    mailPost($this->c, "mailboxes/{$b->id}/delete", ['confirm' => 'wrong@rahman-traders.test'])->assertStatus(422);
    expect($this->fake->mailboxes)->toHaveKey('sales@rahman-traders.test');
    mailPost($this->c, "mailboxes/{$b->id}/delete", ['confirm' => 'Sales@rahman-traders.test'])->assertStatus(202);
    mailTick(2);
    expect($this->fake->mailboxes)->not->toHaveKey('sales@rahman-traders.test')->and(DB::table('mailboxes')->where('id', $b->id)->exists())->toBeFalse();
});

it('will not delete a domain that still has mailboxes', function () {
    mailBox();
    $this->deleteJson(mailUrl($this->c, "domains/{$this->d->id}"), [], ordH($this->c, ['Idempotency-Key' => (string) Str::uuid()]))->assertStatus(409);
    expect($this->fake->domains)->toHaveKey('rahman-traders.test');
});

it('retries a transient failure and does not blindly re-send an ambiguous one', function () {
    $this->fake->fail['createMailbox'] = MailException::transient('timeout');
    $b = mailBox('retry');
    expect($b->status)->toBe('active')->and($this->fake->count('createMailbox'))->toBe(2);

    $this->fake->fail['createMailbox'] = MailException::ambiguous('connection dropped after sending');
    $r = mailPost($this->c, "domains/{$this->d->id}/mailboxes", ['local_part' => 'maybe', 'password' => MAIL_PW])->assertStatus(202);
    mailTick(10);
    $op = DB::table('mail_operations')->where('mailbox_id', $r->json('data.mailbox_id'))->first();
    // the platform never got it, so the read-back finds nothing: it is handed to staff, not sent again
    expect($op->status)->toBe('needs_review')->and($this->fake->count('createMailbox'))->toBe(3);
});

it('a mailbox that already exists on the platform is not adopted silently', function () {
    $this->fake->mailboxes['ghost@rahman-traders.test'] = ['domain' => 'rahman-traders.test', 'active' => true, 'quota_mb' => 100, 'used_bytes' => 0, 'messages' => 0, 'name' => 'x', 'password' => 'x', 'force' => false, 'rev' => 0, 'spam' => null];
    $r = mailPost($this->c, "domains/{$this->d->id}/mailboxes", ['local_part' => 'ghost', 'password' => MAIL_PW])->assertStatus(202);
    mailTick(1);
    $op = DB::table('mail_operations')->where('mailbox_id', $r->json('data.mailbox_id'))->first();
    expect($op->status)->toBe('failed')->and($this->fake->mailboxes['ghost@rahman-traders.test']['password'])->toBe('x');
});

it('warns once per threshold as storage fills, and re-arms when usage drops', function () {
    $b = mailBox('big', ['quota_mb' => 1000]);
    $sync = fn () => app(MailSync::class)->run();
    $this->fake->use('big@rahman-traders.test', 810);
    $sync();
    $sync();
    Notification::assertSentTimes(MailboxQuotaWarning::class, 1);
    $this->fake->use('big@rahman-traders.test', 920);
    $sync();
    Notification::assertSentTimes(MailboxQuotaWarning::class, 2);
    $this->fake->use('big@rahman-traders.test', 100);
    $sync();
    $this->fake->use('big@rahman-traders.test', 850);
    $sync();
    Notification::assertSentTimes(MailboxQuotaWarning::class, 3);
    $row = mailGet($this->c, "mailboxes/{$b->id}")->json('data');
    expect($row['used_mb'])->toBe(850)->and($row['used_percent'])->toBe(85);
});

it('shows the real client settings only once the domain is active', function () {
    $b = mailBox();
    $client = mailGet($this->c, "mailboxes/{$b->id}")->json('data.client');
    expect($client['imap']['host'])->toBe('mail.platform-test.net')->and($client['smtp']['host'])->toBe('mail.platform-test.net')->and($client['username'])->toBe('sales@rahman-traders.test');
});

it('members without service permissions can neither read nor change email', function () {
    $b = mailBox();
    $user = test()->addMember($this->c['org'], 'billing');
    $bill = ['user' => $user, 'org' => $this->c['org'], 'token' => test()->signIn($user)];
    mailGet($bill, "mailboxes/{$b->id}")->assertForbidden();
    mailGet($bill, 'services')->assertForbidden();
    mailPut($bill, "mailboxes/{$b->id}/quota", ['quota_mb' => 2000])->assertForbidden();
    $tech = test()->addMember($this->c['org'], 'technical');
    $techC = ['user' => $tech, 'org' => $this->c['org'], 'token' => test()->signIn($tech)];
    mailGet($techC, "mailboxes/{$b->id}")->assertOk();
    mailGet($this->c, 'services')->assertOk()->assertJsonPath('data.0.package_name', 'Mail Pro (demo)');
    $other = ordCustomer();
    mailGet($other, "mailboxes/{$b->id}")->assertNotFound();
});
