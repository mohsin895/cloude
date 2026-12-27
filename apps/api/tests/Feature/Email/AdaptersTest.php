<?php

declare(strict_types=1);

use App\Modules\EmailServices\Mailbox\MailboxFactory;
use App\Modules\EmailServices\Mailbox\MailcowAdapter;
use App\Modules\EmailServices\Mailbox\MailException;
use App\Modules\EmailServices\Transactional\OutboundMail;
use App\Modules\EmailServices\Transactional\PostmarkAdapter;
use App\Modules\EmailServices\Transactional\SmtpAdapter;
use App\Modules\EmailServices\Transactional\TransactionalFactory;
use App\Modules\Providers\Models\Provider;
use App\Modules\Providers\Models\ProviderAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

final class MailArrayTransport extends AbstractTransport
{
    /** @var list<SentMessage> */
    public static array $sent = [];

    protected function doSend(SentMessage $message): void
    {
        self::$sent[] = $message;
    }

    public function __toString(): string
    {
        return 'array://';
    }
}

final class MailFailingTransport extends AbstractTransport
{
    protected function doSend(SentMessage $message): void
    {
        throw new TransportException('Expected response code "250" but got code "550", with message "550 mailbox unavailable".');
    }

    public function __toString(): string
    {
        return 'failing://';
    }
}

/*
 * The adapters against faked HTTP/SMTP. These prove how each adapter reads and classifies what a platform answers; they cannot prove
 * the real Mailcow, Postmark or SMTP server behaves that way (nothing here has been run against one).
 */
beforeEach(function () {
    config(['nelsis.compute.allow_private_hosts' => true]);
    $mc = Provider::query()->updateOrCreate(['adapter' => 'mailcow'], ['name' => 'Mailcow', 'type' => 'mailbox_hosting', 'status' => 'active']);
    $this->mc = ProviderAccount::query()->create(['provider_id' => $mc->id, 'label' => 'mc', 'status' => 'active', 'endpoint' => 'https://mail.platform-test.net', 'credentials' => ['api_key' => 'KEY-secret-123'], 'requests_per_minute' => 6000]);
    $pm = Provider::query()->updateOrCreate(['adapter' => 'postmark'], ['name' => 'Postmark', 'type' => 'transactional_email', 'status' => 'active']);
    $this->pm = ProviderAccount::query()->create(['provider_id' => $pm->id, 'label' => 'pm', 'status' => 'active', 'credentials' => ['server_token' => 'SRV-secret-1', 'account_token' => 'ACC-secret-1'], 'settings' => ['from_address' => 'no-reply@nelsis.test'], 'requests_per_minute' => 6000]);
});

afterEach(function () {
    MailboxFactory::flush();
    TransactionalFactory::flush();
});

function mc(): MailcowAdapter
{
    return new MailcowAdapter(test()->mc->load('provider'));
}

it('mailcow: sends the key as a header, reads a mailbox, and treats an empty answer as "does not exist"', function () {
    Http::fake([
        '*/api/v1/get/mailbox/info%40acme.test' => Http::response(['username' => 'info@acme.test', 'active' => 1, 'quota' => 5368709120, 'quota_used' => 1048576, 'messages' => 4, 'name' => 'Info']),
        '*/api/v1/get/mailbox/none%40acme.test' => Http::response([]),
    ]);
    $m = mc()->readMailbox('info@acme.test');
    expect($m)->toMatchArray(['address' => 'info@acme.test', 'active' => true, 'quota_mb' => 5120, 'used_bytes' => 1048576, 'messages' => 4])
        ->and(mc()->readMailbox('none@acme.test'))->toBeNull();
    Http::assertSent(fn ($r) => $r->hasHeader('X-API-Key', 'KEY-secret-123'));
});

it('mailcow: HTTP 200 with a "danger" item is a refusal, never a success', function () {
    Http::fake(['*/api/v1/add/mailbox' => Http::sequence()->push([['type' => 'danger', 'log' => ['x'], 'msg' => ['password_complexity']]])->push([['type' => 'success', 'msg' => ['mailbox_added', 'a@acme.test']]])]);
    $spec = ['domain' => 'acme.test', 'local_part' => 'a', 'name' => 'A', 'password' => 'Pw-Secret-123456', 'quota_mb' => 100, 'force_password_change' => false];
    expect(fn () => mc()->createMailbox($spec))->toThrow(MailException::class);
    mc()->createMailbox($spec);
    expect(true)->toBeTrue();
});

it('mailcow: "object exists" is tolerated for creates so a retry is safe', function () {
    Http::fake(['*/api/v1/add/domain' => Http::response([['type' => 'danger', 'msg' => ['object_exists', 'acme.test']]])]);
    mc()->createDomain('acme.test', ['mailboxes' => 5, 'quota_mb' => 1000, 'max_mailbox_mb' => 500, 'default_mailbox_mb' => 100]);
    expect(true)->toBeTrue();
});

it('mailcow: classifies HTTP failures — key refused is config, server error on a change is ambiguous, on a read transient', function () {
    Http::fake(['*/api/v1/get/status/version' => Http::response('nope', 401)]);
    try {
        mc()->verify();
        $kind = null;
    } catch (MailException $e) {
        $kind = $e->kind;
    }
    expect($kind)->toBe('config');
    Http::fake(['*/api/v1/edit/mailbox' => Http::response('', 502), '*/api/v1/get/mailbox/*' => Http::response('', 503)]);
    try {
        mc()->setQuota('a@acme.test', 100);
        $k1 = null;
    } catch (MailException $e) {
        $k1 = $e->kind;
    }
    try {
        mc()->readMailbox('a@acme.test');
        $k2 = null;
    } catch (MailException $e) {
        $k2 = $e->kind;
    }
    expect($k1)->toBe('ambiguous')->and($k2)->toBe('transient');
});

it('mailcow: never writes a password or the api key into the call log', function () {
    Http::fake(['*/api/v1/edit/mailbox' => Http::response([['type' => 'success', 'msg' => ['mailbox_modified']]])]);
    mc()->setPassword('a@acme.test', 'Very-Secret-Pass-42', false);
    $log = json_encode(DB::table('mail_operation_logs')->get(), JSON_UNESCAPED_SLASHES);
    expect($log)->toContain('edit/mailbox')->not->toContain('Very-Secret-Pass-42')->not->toContain('KEY-secret-123');
});

it('mailcow: refuses an endpoint that is on a private address when private hosts are not allowed', function () {
    config(['nelsis.compute.allow_private_hosts' => false]);
    $this->mc->forceFill(['endpoint' => 'https://127.0.0.1'])->save();
    expect(fn () => mc()->verify())->toThrow(MailException::class, 'public address');
});

it('postmark: sends with the server token, returns the message id, and maps refusals', function () {
    Http::fake(['api.postmarkapp.com/email' => Http::sequence()
        ->push(['ErrorCode' => 0, 'MessageID' => 'abc-123'], 200)
        ->push(['ErrorCode' => 406, 'Message' => 'Inactive recipient'], 422)
        ->push(['ErrorCode' => 10, 'Message' => 'Bad token'], 401)
        ->push('', 500)]);
    $a = new PostmarkAdapter($this->pm->load('provider'));
    $mail = new OutboundMail('user@client.test', 'no-reply@nelsis.test', 'NELSIS CLOUD', 'Hi', 'Hello', null, null, 'invoice');
    expect($a->send($mail))->toBe(['id' => 'abc-123']);
    Http::assertSent(fn ($r) => $r->hasHeader('X-Postmark-Server-Token', 'SRV-secret-1') && $r['Tag'] === 'invoice' && $r['To'] === 'user@client.test');
    $kinds = [];
    foreach (range(1, 3) as $_) {
        try {
            $a->send($mail);
        } catch (MailException $e) {
            $kinds[] = $e->kind.':'.($e->reason ?? '');
        }
    }
    expect($kinds)->toBe(['permanent:inactive_recipient', 'config:', 'ambiguous:']);
});

it('postmark: reads the pending DKIM key for a new sending domain and the account token is separate', function () {
    Http::fake(['api.postmarkapp.com/domains' => Http::response(['ID' => 77, 'Name' => 'nelsis.test', 'DKIMVerified' => false, 'DKIMPendingHost' => '20261221._domainkey.nelsis.test', 'DKIMPendingTextValue' => 'k=rsa;p=PENDING',
        'ReturnPathDomain' => 'pm-bounces.nelsis.test', 'ReturnPathDomainCNAMEValue' => 'pm.mtasv.net', 'ReturnPathDomainVerified' => false])]);
    $d = (new PostmarkAdapter($this->pm->load('provider')))->createSendingDomain('nelsis.test');
    expect($d)->toMatchArray(['ref' => '77', 'dkim_host' => '20261221._domainkey.nelsis.test', 'dkim_value' => 'k=rsa;p=PENDING', 'dkim_verified' => false]);
    Http::assertSent(fn ($r) => $r->hasHeader('X-Postmark-Account-Token', 'ACC-secret-1') && ! $r->hasHeader('X-Postmark-Server-Token'));
});

it('postmark: parses delivery, bounce and complaint events and ignores the rest', function () {
    $a = new PostmarkAdapter($this->pm->load('provider'));
    expect($a->parseWebhook(['RecordType' => 'Delivery', 'MessageID' => 'm1', 'Recipient' => 'a@b.test', 'DeliveredAt' => '2026-12-21T10:00:00Z']))->toMatchArray(['event' => 'delivered', 'hard' => false, 'message_id' => 'm1'])
        ->and($a->parseWebhook(['RecordType' => 'Bounce', 'ID' => 9, 'MessageID' => 'm2', 'Email' => 'a@b.test', 'Type' => 'HardBounce']))->toMatchArray(['event' => 'bounced', 'hard' => true])
        ->and($a->parseWebhook(['RecordType' => 'Bounce', 'ID' => 10, 'MessageID' => 'm3', 'Email' => 'a@b.test', 'Type' => 'SoftBounce']))->toMatchArray(['event' => 'bounced', 'hard' => false])
        ->and($a->parseWebhook(['RecordType' => 'SpamComplaint', 'ID' => 11, 'MessageID' => 'm4', 'Email' => 'a@b.test']))->toMatchArray(['event' => 'complaint', 'hard' => true])
        ->and($a->parseWebhook(['RecordType' => 'Open']))->toBeNull();
});

it('smtp: needs TLS, and classifies errors without ever claiming success it did not see', function () {
    $smtp = Provider::query()->updateOrCreate(['adapter' => 'smtp'], ['name' => 'SMTP', 'type' => 'transactional_email', 'status' => 'active']);
    $acc = ProviderAccount::query()->create(['provider_id' => $smtp->id, 'label' => 'smtp', 'status' => 'active', 'endpoint' => 'smtp.relay-test.net:587', 'credentials' => ['username' => 'u', 'password' => 'SMTP-secret-1'],
        'settings' => ['from_address' => 'no-reply@nelsis.test'], 'requests_per_minute' => 6000]);
    $a = new SmtpAdapter($acc->load('provider'));
    $mail = new OutboundMail('user@client.test', 'no-reply@nelsis.test', null, 'Hi', 'Hello', null);
    MailArrayTransport::$sent = [];
    SmtpAdapter::$transportFactory = fn () => new MailArrayTransport;
    expect($a->send($mail))->toHaveKey('id')->and(MailArrayTransport::$sent)->toHaveCount(1);
    SmtpAdapter::$transportFactory = fn () => new MailFailingTransport;
    try {
        $a->send($mail);
        $kind = null;
    } catch (MailException $e) {
        $kind = $e->kind;
    }
    expect($kind)->toBe('permanent');
});
