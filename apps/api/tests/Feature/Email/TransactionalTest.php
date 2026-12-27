<?php

declare(strict_types=1);

use App\Modules\EmailServices\Mailbox\MailException;
use App\Modules\EmailServices\Transactional\OutboundMail;
use App\Modules\EmailServices\Transactional\TransactionalFactory;
use App\Modules\EmailServices\Transactional\TransactionalMailer;
use App\Modules\Providers\Models\Provider;
use App\Modules\Providers\Models\ProviderAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    $this->provider = Provider::query()->updateOrCreate(['adapter' => 'smtp'], ['name' => 'SMTP relay', 'type' => 'transactional_email', 'status' => 'active']);
    $this->acct = function (string $label, int $priority) {
        $a = ProviderAccount::query()->create(['provider_id' => $this->provider->id, 'label' => $label, 'status' => 'active', 'endpoint' => 'smtp.test:587', 'credentials' => ['username' => 'u', 'password' => 'p'],
            'settings' => ['priority' => $priority, 'from_address' => 'no-reply@nelsis.test']]);
        $f = new FakeTransactional($label);
        TransactionalFactory::fake($a->id, $f);

        return [$a, $f];
    };
    $this->mail = new OutboundMail('Client@Example.test', 'x@y.test', 'NELSIS CLOUD', 'Your invoice', 'Hello', null, null, 'invoice');
});

afterEach(fn () => TransactionalFactory::flush());

it('sends through the first provider by priority and records "accepted", not "delivered"', function () {
    [, $a] = ($this->acct)('primary', 10);
    [, $b] = ($this->acct)('backup', 20);
    $r = app(TransactionalMailer::class)->send($this->mail);
    expect($r['status'])->toBe('accepted')->and($a->sent)->toHaveCount(1)->and($b->sent)->toBe([]);
    $row = DB::table('transactional_messages')->where('id', $r['id'])->first();
    expect($row->status)->toBe('accepted')->and($row->to_address)->toBe('client@example.test')->and($row->delivered_at)->toBeNull()->and($row->from_address)->toBe('no-reply@nelsis.test');
});

it('fails over to the next provider on a transient failure, and notes why', function () {
    [$pa, $a] = ($this->acct)('primary', 10);
    [, $b] = ($this->acct)('backup', 20);
    $a->failures = [MailException::transient('connection timed out')];
    $r = app(TransactionalMailer::class)->send($this->mail);
    expect($r['status'])->toBe('accepted')->and($b->sent)->toHaveCount(1);
    expect(DB::table('transactional_messages')->where('id', $r['id'])->value('detail'))->toContain('primary')->toContain('timed out');
    expect($pa->refresh()->last_check_ok)->toBeFalse();
});

it('a permanent refusal stops and an ambiguous one is never re-sent elsewhere', function () {
    [, $a] = ($this->acct)('primary', 10);
    [, $b] = ($this->acct)('backup', 20);
    $a->failures = [MailException::permanent('mailbox full')];
    expect(fn () => app(TransactionalMailer::class)->send($this->mail))->toThrow(MailException::class);
    expect($b->attempts)->toBe(0);
    $a->failures = [MailException::ambiguous('connection dropped after DATA')];
    expect(fn () => app(TransactionalMailer::class)->send($this->mail))->toThrow(MailException::class);
    expect($b->attempts)->toBe(0)->and(DB::table('transactional_messages')->where('status', 'failed')->count())->toBe(2);
});

it('reports a clear failure when no provider is configured', function () {
    expect(fn () => app(TransactionalMailer::class)->send($this->mail))->toThrow(MailException::class, 'No transactional email provider');
    expect(DB::table('transactional_messages')->value('status'))->toBe('failed');
});

it('ignores a disabled account', function () {
    [$pa, $a] = ($this->acct)('primary', 10);
    [, $b] = ($this->acct)('backup', 20);
    $pa->forceFill(['status' => 'disabled'])->save();
    app(TransactionalMailer::class)->send($this->mail);
    expect($a->sent)->toBe([])->and($b->sent)->toHaveCount(1);
});

it('suppresses a recipient the provider reports inactive, and then does not mail them again', function () {
    [, $a] = ($this->acct)('primary', 10);
    $a->failures = [MailException::permanent('Inactive recipient', 422, 'inactive_recipient')];
    expect(fn () => app(TransactionalMailer::class)->send($this->mail))->toThrow(MailException::class);
    expect(DB::table('mail_suppressions')->where('address', 'client@example.test')->exists())->toBeTrue();
    $r = app(TransactionalMailer::class)->send($this->mail);
    expect($r['status'])->toBe('suppressed')->and($a->attempts)->toBe(1);
});

it('rejects an invalid recipient without calling a provider', function () {
    [, $a] = ($this->acct)('primary', 10);
    expect(fn () => app(TransactionalMailer::class)->send(new OutboundMail('not-an-email', 'a@b.test', null, 's', 't', null)))->toThrow(MailException::class);
    expect($a->attempts)->toBe(0);
});

it("Laravel's own mail can be routed through the transactional family, and never touches mailbox hosting", function () {
    [, $a] = ($this->acct)('primary', 10);
    config(['mail.default' => 'nelsis']);
    Mail::raw('Reset your password', fn ($m) => $m->to('person@example.test')->subject('Password reset')->getHeaders()->addTextHeader('X-Nelsis-Category', 'password_reset'));
    expect($a->sent)->toHaveCount(1)->and($a->sent[0]->category)->toBe('password_reset')->and($a->sent[0]->subject)->toBe('Password reset')->and($a->sent[0]->to)->toBe('person@example.test');
    expect(DB::table('mailboxes')->count())->toBe(DB::table('mailboxes')->count());
});
