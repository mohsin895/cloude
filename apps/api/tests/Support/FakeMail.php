<?php

declare(strict_types=1);

use App\Modules\EmailServices\Mailbox\MailboxFactory;
use App\Modules\EmailServices\Mailbox\MailboxProviderAdapter;
use App\Modules\EmailServices\Mailbox\MailException;
use App\Modules\EmailServices\Services\DnsResolver;
use App\Modules\EmailServices\Services\MailOperations;
use App\Modules\EmailServices\Transactional\OutboundMail;
use App\Modules\EmailServices\Transactional\TransactionalAdapter;
use App\Modules\Providers\Models\Provider;
use App\Modules\Providers\Models\ProviderAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * An in-memory mailbox platform for the email tests. Objects are created at once but only show in a read after $readsUntilVisible
 * reads, so the tests can prove nothing is reported before the platform confirms it. Errors can be injected per method (thrown once).
 * Passwords are kept so the tests can prove what reached the platform, never so they can be read back through the product.
 */
final class FakeMailbox implements MailboxProviderAdapter
{
    /** @var array<string, array<string, mixed>> */
    public array $domains = [];

    /** @var array<string, array<string, mixed>> address => state */
    public array $mailboxes = [];

    /** @var array<string, array<string, mixed>> "domain/selector" => key */
    public array $dkim = [];

    /** @var array<string, array<string, list<string>>> domain => list => entries */
    public array $lists = [];

    /** @var array<string, array<string, mixed>> ref => job */
    public array $jobs = [];

    /** @var list<array{id: string, from: string, subject: string, score: float, created_at: ?string}> */
    public array $quarantine = [];

    /** @var list<string> */
    public array $calls = [];

    /** @var array<string, MailException> method => thrown by that method (once) */
    public array $fail = [];

    public int $readsUntilVisible = 0;

    /** @var array<string, int> */
    private array $reads = [];

    private int $seq = 0;

    public function __construct(public array $caps = []) {}

    public function capabilities(): array
    {
        return $this->caps + ['domains' => true, 'mailboxes' => true, 'quota' => true, 'password' => true, 'suspend' => true, 'dkim' => true, 'spam' => true, 'sender_lists' => true,
            'migration' => true, 'queue' => true, 'quarantine' => true];
    }

    public function verify(): array
    {
        $this->hit('verify');

        return ['detail' => 'fake mail platform reachable', 'version' => 'fake-1'];
    }

    public function readDomain(string $domain): ?array
    {
        $this->hit('readDomain');
        if (! isset($this->domains[$domain]) || ! $this->visible("d:$domain")) {
            return null;
        }

        return ['active' => true, 'mailboxes' => count(array_filter($this->mailboxes, fn ($m) => $m['domain'] === $domain)), 'bytes_used' => array_sum(array_map(fn ($m) => $m['used_bytes'], array_filter($this->mailboxes, fn ($m) => $m['domain'] === $domain)))];
    }

    public function createDomain(string $domain, array $limits): void
    {
        $this->hit('createDomain');
        $this->domains[$domain] = ['limits' => $limits];
    }

    public function deleteDomain(string $domain): void
    {
        $this->hit('deleteDomain');
        unset($this->domains[$domain]);
    }

    public function readDkim(string $domain, string $selector): ?array
    {
        $this->hit('readDkim');
        $k = $this->dkim["$domain/$selector"] ?? null;

        return $k ? ['selector' => $selector, 'public_key' => $k['public_key'], 'txt' => 'v=DKIM1;k=rsa;t=s;s=email;p='.$k['public_key']] : null;
    }

    public function createDkim(string $domain, string $selector, int $bits): void
    {
        $this->hit('createDkim');
        $this->dkim["$domain/$selector"] = ['public_key' => 'MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA'.Str::random(24)];
    }

    public function readMailbox(string $address): ?array
    {
        $this->hit('readMailbox');
        $m = $this->mailboxes[$address] ?? null;
        if (! $m || ! $this->visible("m:$address:".$m['rev'])) {
            return null;
        }

        return ['address' => $address, 'active' => $m['active'], 'quota_mb' => $m['quota_mb'], 'used_bytes' => $m['used_bytes'], 'messages' => $m['messages'], 'name' => $m['name']];
    }

    public function createMailbox(array $spec): void
    {
        $this->hit('createMailbox');
        $addr = $spec['local_part'].'@'.$spec['domain'];
        $this->mailboxes[$addr] = ['domain' => $spec['domain'], 'active' => true, 'quota_mb' => $spec['quota_mb'], 'used_bytes' => 0, 'messages' => 0, 'name' => $spec['name'], 'password' => $spec['password'], 'force' => $spec['force_password_change'], 'rev' => 0, 'spam' => null];
    }

    public function setMailboxActive(string $address, bool $active): void
    {
        $this->hit('setMailboxActive');
        $this->mailboxes[$address]['active'] = $active;
    }

    public function setPassword(string $address, string $password, bool $forceChange): void
    {
        $this->hit('setPassword');
        $this->mailboxes[$address]['password'] = $password;
        $this->mailboxes[$address]['force'] = $forceChange;
    }

    public function setQuota(string $address, int $quotaMb): void
    {
        $this->hit('setQuota');
        $this->mailboxes[$address]['quota_mb'] = $quotaMb;
        $this->mailboxes[$address]['rev']++;
    }

    public function deleteMailbox(string $address): void
    {
        $this->hit('deleteMailbox');
        unset($this->mailboxes[$address]);
    }

    public function setSpamScore(string $address, string $score): void
    {
        $this->hit('setSpamScore');
        $this->mailboxes[$address]['spam'] = $score;
    }

    public function setSenderList(string $domain, string $list, array $entries): void
    {
        $this->hit('setSenderList');
        $this->lists[$domain][$list] = $entries;
    }

    public function quarantine(string $domain, int $limit = 50): array
    {
        $this->hit('quarantine');

        return array_slice($this->quarantine, 0, $limit);
    }

    public function queue(): array
    {
        $this->hit('queue');

        return ['total' => 3, 'deferred' => 1];
    }

    public function createSyncJob(string $address, array $spec): string
    {
        $this->hit('createSyncJob');
        $ref = 'job-'.++$this->seq;
        $this->jobs[$ref] = ['address' => $address, 'spec' => $spec];

        return $ref;
    }

    public function readSyncJobs(string $address): array
    {
        $this->hit('readSyncJobs');
        $out = [];
        foreach ($this->jobs as $ref => $j) {
            if ($j['address'] === $address) {
                $out[] = ['ref' => $ref, 'host' => $j['spec']['host'], 'user' => $j['spec']['user'], 'active' => true, 'running' => false, 'last_run' => null, 'message' => 'Success - No new mail'];
            }
        }

        return $out;
    }

    public function deleteSyncJob(string $ref): void
    {
        $this->hit('deleteSyncJob');
        unset($this->jobs[$ref]);
    }

    public function count(string $method): int
    {
        return count(array_filter($this->calls, fn ($c) => $c === $method));
    }

    /** Make a mailbox look used, as the platform would report it. */
    public function use(string $address, int $mb, int $messages = 10): void
    {
        $this->mailboxes[$address]['used_bytes'] = $mb * 1048576;
        $this->mailboxes[$address]['messages'] = $messages;
    }

    private function visible(string $key): bool
    {
        $this->reads[$key] = ($this->reads[$key] ?? 0) + 1;

        return $this->reads[$key] > $this->readsUntilVisible;
    }

    private function hit(string $method): void
    {
        $this->calls[] = $method;
        if (isset($this->fail[$method])) {
            $e = $this->fail[$method];
            unset($this->fail[$method]);
            throw $e;
        }
    }
}

final class FakeTransactional implements TransactionalAdapter
{
    /** @var list<OutboundMail> */
    public array $sent = [];

    /** @var list<MailException> thrown by the next send() calls, in order */
    public array $failures = [];

    public int $attempts = 0;

    public function __construct(public string $name = 'fake') {}

    public function capabilities(): array
    {
        return ['send' => true, 'domains' => true, 'webhooks' => true];
    }

    public function verify(): array
    {
        return ['detail' => 'fake transactional reachable'];
    }

    public function send(OutboundMail $mail): array
    {
        $this->attempts++;
        if ($this->failures) {
            throw array_shift($this->failures);
        }
        $this->sent[] = $mail;

        return ['id' => $this->name.'-'.count($this->sent)];
    }

    public function readSendingDomain(string $domain): ?array
    {
        return null;
    }

    public function createSendingDomain(string $domain): array
    {
        return ['ref' => 'sd-1', 'dkim_host' => '2026._domainkey.'.$domain, 'dkim_value' => 'k=rsa; p=MIGfMA0', 'return_path_host' => 'pm-bounces.'.$domain, 'return_path_value' => 'pm.mtasv.net', 'dkim_verified' => false, 'return_path_verified' => false];
    }

    public function verifySendingDomain(string $ref): array
    {
        return ['dkim_verified' => true, 'return_path_verified' => false];
    }

    public function parseWebhook(array $payload): ?array
    {
        return null;
    }
}

final class FakeDns implements DnsResolver
{
    /** @var array<string, list<string>|null> */
    public array $txt = [];

    /** @var array<string, list<array{priority: int, host: string}>|null> */
    public array $mx = [];

    /** @var array<string, list<string>|null> */
    public array $cname = [];

    public function txt(string $name): ?array
    {
        return array_key_exists($name, $this->txt) ? $this->txt[$name] : [];
    }

    public function mx(string $name): ?array
    {
        return array_key_exists($name, $this->mx) ? $this->mx[$name] : [];
    }

    public function cname(string $name): ?array
    {
        return array_key_exists($name, $this->cname) ? $this->cname[$name] : [];
    }
}

/**
 * A mail platform account with a fake behind it, an active "Mail Pro" service for the customer, and a fake DNS.
 *
 * @return array{account: ProviderAccount, fake: FakeMailbox, dns: FakeDns, service: string}
 */
function mailEnv(array $c, string $plan = 'mail-pro'): array
{
    $provider = Provider::query()->updateOrCreate(['adapter' => 'mailcow'], ['name' => 'Mailcow', 'type' => 'mailbox_hosting', 'status' => 'active']);
    $account = ProviderAccount::query()->create(['provider_id' => $provider->id, 'label' => 'Mailcow test', 'status' => 'active', 'endpoint' => 'https://mail.platform-test.net', 'credentials' => ['api_key' => 'KEY-secret-123'],
        'settings' => ['mail_host' => 'mail.platform-test.net', 'mx_hosts' => [['host' => 'mx1.platform-test.net', 'priority' => 10]], 'spf_include' => 'spf.platform-test.net', 'webmail_url' => 'https://webmail.platform-test.net'], 'requests_per_minute' => 6000]);
    $fake = new FakeMailbox;
    MailboxFactory::fake($account->id, $fake);
    $dns = new FakeDns;
    app()->instance(DnsResolver::class, $dns);
    $planId = ordPlan('business-email', $plan);
    $service = strtolower((string) Str::ulid());
    DB::table('services')->insert(['id' => $service, 'organization_id' => $c['org']->id, 'product_id' => DB::table('plans')->where('id', $planId)->value('product_id'), 'plan_id' => $planId, 'status' => 'active',
        'label' => 'Business email', 'activated_at' => now(), 'mail_account_id' => $account->id, 'created_at' => now(), 'updated_at' => now()]);

    return ['account' => $account, 'fake' => $fake, 'dns' => $dns, 'service' => $service];
}

/** Publish the records a domain needs into the fake DNS, as a customer would at their DNS host. */
function mailPublish(FakeDns $dns, string $domain, array $plan): void
{
    foreach ($plan as $r) {
        $name = $r['name'] === '@' ? $domain : $r['name'].'.'.$domain;
        match ($r['type']) {
            'TXT' => $dns->txt[$name] = array_values(array_unique(array_merge($dns->txt[$name] ?? [], [(string) $r['content']]))),
            'MX' => $dns->mx[$name] = array_merge($dns->mx[$name] ?? [], [['priority' => (int) $r['priority'], 'host' => rtrim((string) $r['content'], '.')]]),
            'CNAME' => $dns->cname[$name] = [rtrim((string) $r['content'], '.')],
            default => null,
        };
    }
}

function mailRow(string $domain): ?object
{
    return DB::table('mail_domains')->where('domain', $domain)->first();
}

function mailOp(string $action, ?string $domainId = null): ?object
{
    return DB::table('mail_operations')->where('action', $action)->when($domainId, fn ($q) => $q->where('mail_domain_id', $domainId))->orderByDesc('created_at')->first();
}

function mailTick(int $times = 1, int $seconds = 120): void
{
    for ($i = 0; $i < $times; $i++) {
        test()->travel($seconds)->seconds();
        app(MailOperations::class)->dispatchDue();
    }
}

function mailUrl(array $c, string $path): string
{
    return api('organizations/'.$c['org']->id.'/email/'.$path);
}

function mailPost(array $c, string $path, array $body = [], ?string $key = null): TestResponse
{
    return test()->postJson(mailUrl($c, $path), $body, ordH($c, ['Idempotency-Key' => $key ?? (string) Str::uuid()]));
}

function mailPut(array $c, string $path, array $body = [], ?string $key = null): TestResponse
{
    return test()->putJson(mailUrl($c, $path), $body, ordH($c, ['Idempotency-Key' => $key ?? (string) Str::uuid()]));
}

function mailGet(array $c, string $path): TestResponse
{
    return test()->getJson(mailUrl($c, $path), ordH($c));
}

/** A domain that is verified, set up on the (fake) platform and active, with the DNS plan published. @return object the mail_domains row */
function mailActiveDomain(array $c, array $env, string $name = 'rahman-traders.test'): object
{
    $res = mailPost($c, "services/{$env['service']}/domains", ['domain' => $name])->assertCreated();
    $id = $res->json('data.id');
    mailPublish($env['dns'], $name, array_values(array_filter($res->json('data.dns.records'), fn ($r) => $r['purpose'] === 'ownership')));
    mailPost($c, "domains/$id/check")->assertOk();
    mailTick(2);
    $full = mailGet($c, "domains/$id")->assertOk()->json('data.dns.records');
    mailPublish($env['dns'], $name, $full);
    mailPost($c, "domains/$id/check")->assertOk();

    return mailRow($name);
}
