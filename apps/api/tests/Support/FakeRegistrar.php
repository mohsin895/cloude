<?php

declare(strict_types=1);

use App\Modules\Domains\Registrar\RegistrarAdapter;
use App\Modules\Domains\Registrar\RegistrarException;
use App\Modules\Domains\Registrar\RegistrarFactory;
use App\Modules\Domains\Services\DomainOperations;
use App\Modules\Providers\Models\Provider;
use App\Modules\Providers\Models\ProviderAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * An in-memory registrar for the domain tests. A registration or renewal is "accepted" immediately but only shows in read()
 * after $readsUntilVisible reads, so the tests can prove nothing is reported before the registrar confirms it. Errors can be
 * injected per method.
 */
final class FakeRegistrar implements RegistrarAdapter
{
    /** @var array<string, array<string, mixed>> fqdn => state */
    public array $domains = [];

    /** @var array<string, string> fqdn => 'available'|'taken' (anything else: available) */
    public array $names = [];

    /** @var list<string> */
    public array $calls = [];

    /** @var array<string, RegistrarException|Closure> method => thrown by that method (once) */
    public array $fail = [];

    public int $readsUntilVisible = 0;

    public bool $premium = false;

    /** @var array<string, list<array<string, mixed>>> */
    public array $records = [];

    /** @var array<string, int> */
    private array $reads = [];

    private int $seq = 0;

    public function __construct(public array $caps = []) {}

    public function key(): string
    {
        return 'dnsimple';
    }

    public function verify(): array
    {
        $this->hit('verify');

        return ['detail' => 'fake registrar reachable'];
    }

    public function capabilities(): array
    {
        return $this->caps + ['check' => true, 'prices' => true, 'register' => true, 'transfer_in' => true, 'transfer_status' => true, 'transfer_cancel' => true, 'renew' => true,
            'restore' => false, 'contacts_create' => true, 'contacts_update' => false, 'nameservers' => true, 'auto_renew' => true, 'privacy' => true, 'lock' => true, 'dnssec' => true,
            'auth_code_email' => true, 'auth_code_returned' => false, 'dns' => true, 'webhooks' => true];
    }

    public function check(string $fqdn): array
    {
        $this->hit('check');

        return ['status' => isset($this->domains[$fqdn]) || ($this->names[$fqdn] ?? 'available') === 'taken' ? 'taken' : 'available', 'premium' => $this->premium];
    }

    public function prices(string $fqdn): ?array
    {
        return ['registration' => '10.00', 'renewal' => '12.00', 'transfer' => '9.00', 'restore' => null, 'premium' => $this->premium];
    }

    public function read(string $fqdn): ?array
    {
        $this->hit('read');
        $d = $this->domains[$fqdn] ?? null;
        if (! $d) {
            return null;
        }
        $this->reads[$fqdn] = ($this->reads[$fqdn] ?? 0) + 1;
        $visible = $this->reads[$fqdn] > $this->readsUntilVisible;
        if (! $visible) {
            return ['fqdn' => $fqdn, 'ref' => $d['ref'], 'state' => 'hosted', 'raw_state' => 'hosted', 'expires_at' => null, 'auto_renew' => false, 'privacy' => false];
        }

        return ['fqdn' => $fqdn, 'ref' => $d['ref'], 'state' => 'registered', 'raw_state' => 'registered', 'expires_at' => $d['expires_at'], 'auto_renew' => $d['auto_renew'], 'privacy' => $d['privacy']];
    }

    public function createContact(array $contact): string
    {
        $this->hit('createContact');

        return 'c-'.++$this->seq;
    }

    public function register(string $fqdn, string $contactRef, int $years, bool $privacy, bool $autoRenew): array
    {
        $this->hit('register');
        if (isset($this->domains[$fqdn])) {
            throw RegistrarException::permanent('Domain is taken.');
        }
        $this->domains[$fqdn] = $this->fresh($years, $privacy);

        return ['ref' => $this->domains[$fqdn]['ref'], 'state' => 'registering'];
    }

    public function transferIn(string $fqdn, string $authCode, string $contactRef, bool $privacy, bool $autoRenew): array
    {
        $this->hit('transferIn');
        if ($authCode !== 'GOOD-CODE') {
            throw RegistrarException::permanent('The authorization code was refused.');
        }
        $this->domains[$fqdn] = $this->fresh(1, $privacy) + ['transfer' => true];

        return ['ref' => 'tr-'.++$this->seq, 'state' => 'transferring', 'description' => 'Waiting for the losing registrar'];
    }

    public function transferStatus(string $fqdn, string $ref): ?array
    {
        return ['ref' => $ref, 'state' => 'transferring', 'description' => null];
    }

    public function cancelTransfer(string $fqdn, string $ref): void
    {
        $this->hit('cancelTransfer');
        unset($this->domains[$fqdn]);
    }

    public function renew(string $fqdn, int $years): array
    {
        $this->hit('renew');
        $this->domains[$fqdn]['expires_at'] = CarbonImmutable::parse($this->domains[$fqdn]['expires_at'])->addYears($years)->toIso8601String();
        $this->reads[$fqdn] = 0;

        return ['ref' => 'rn-'.++$this->seq, 'state' => 'renewed'];
    }

    public function nameservers(string $fqdn): array
    {
        return $this->domains[$fqdn]['ns'] ?? ['ns1.dnsimple.com', 'ns2.dnsimple-edge.net'];
    }

    public function setNameservers(string $fqdn, array $nameservers): void
    {
        $this->hit('setNameservers');
        $this->domains[$fqdn]['ns'] = $nameservers;
    }

    public function setAutoRenew(string $fqdn, bool $on): void
    {
        $this->hit('setAutoRenew');
        $this->domains[$fqdn]['auto_renew'] = $on;
    }

    public function setPrivacy(string $fqdn, bool $on): void
    {
        $this->hit('setPrivacy');
        $this->domains[$fqdn]['privacy'] = $on;
    }

    public function setLock(string $fqdn, bool $on): void
    {
        $this->hit('setLock');
        $this->domains[$fqdn]['locked'] = $on;
    }

    public function dnssec(string $fqdn): bool
    {
        return (bool) ($this->domains[$fqdn]['dnssec'] ?? false);
    }

    public function setDnssec(string $fqdn, bool $on): void
    {
        $this->hit('setDnssec');
        $this->domains[$fqdn]['dnssec'] = $on;
    }

    public function authorizeTransferOut(string $fqdn): void
    {
        $this->hit('authorizeTransferOut');
        $this->domains[$fqdn]['locked'] = false;
    }

    public function listRecords(string $zone): array
    {
        return $this->records[$zone] ?? [['ref' => 'sys-1', 'type' => 'NS', 'name' => '@', 'content' => 'ns1.dnsimple.com', 'ttl' => 3600, 'priority' => null, 'system' => true],
            ['ref' => 'sys-2', 'type' => 'NS', 'name' => '@', 'content' => 'ns2.dnsimple-edge.net', 'ttl' => 3600, 'priority' => null, 'system' => true]];
    }

    public function createRecord(string $zone, array $record): string
    {
        $this->hit('createRecord');
        $ref = 'r-'.++$this->seq;
        $this->records[$zone] = $this->listRecords($zone);
        $this->records[$zone][] = $record + ['ref' => $ref, 'system' => false];

        return $ref;
    }

    public function updateRecord(string $zone, string $ref, array $record): void
    {
        $this->hit('updateRecord');
        foreach ($this->records[$zone] ?? [] as $i => $r) {
            if ($r['ref'] === $ref) {
                $this->records[$zone][$i] = $record + ['ref' => $ref, 'system' => false];
            }
        }
    }

    public function deleteRecord(string $zone, string $ref): void
    {
        $this->hit('deleteRecord');
        $this->records[$zone] = array_values(array_filter($this->records[$zone] ?? [], fn ($r) => $r['ref'] !== $ref));
    }

    public function parseWebhook(array $payload): ?array
    {
        return isset($payload['name']) ? ['event' => (string) ($payload['event'] ?? 'domain.updated'), 'fqdn' => (string) $payload['name'], 'id' => isset($payload['id']) ? (string) $payload['id'] : null] : null;
    }

    public function count(string $method): int
    {
        return count(array_filter($this->calls, fn ($c) => $c === $method));
    }

    /** @return array<string, mixed> */
    private function fresh(int $years, bool $privacy): array
    {
        return ['ref' => 'd-'.++$this->seq, 'expires_at' => now()->addYears($years)->toIso8601String(), 'auto_renew' => false, 'privacy' => $privacy, 'locked' => true, 'ns' => ['ns1.dnsimple.com', 'ns2.dnsimple-edge.net']];
    }

    private function hit(string $method): void
    {
        $this->calls[] = $method;
        if ($e = $this->fail[$method] ?? null) {
            unset($this->fail[$method]);
            throw $e instanceof Closure ? $e() : $e;
        }
    }
}

/** A registrar account routed to the given TLDs, backed by a fake. @return array{account: ProviderAccount, fake: FakeRegistrar} */
function domRegistrar(array $tlds = ['.com'], array $caps = []): array
{
    $provider = Provider::query()->updateOrCreate(['adapter' => 'dnsimple'], ['name' => 'DNSimple', 'type' => 'registrar', 'status' => 'active']);
    $account = ProviderAccount::query()->create(['provider_id' => $provider->id, 'label' => 'DNSimple test', 'status' => 'active', 'endpoint' => 'https://api.sandbox.dnsimple.com',
        'credentials' => ['api_token' => 'TOKEN-secret-123', 'account_id' => '1234', 'webhook_secret' => 'whsec-test-'.str_repeat('a', 30)], 'requests_per_minute' => 6000]);
    DB::table('tlds')->whereIn('tld', $tlds)->update(['registrar_account_id' => $account->id, 'manual' => false, 'dnssec_supported' => true, 'lock_supported' => true]);
    $fake = new FakeRegistrar($caps);
    RegistrarFactory::fake($account->id, $fake);

    return ['account' => $account, 'fake' => $fake];
}

/** Place and pay for a cart of one domain item; returns the order id. */
function domOrder(array $c, array $item): string
{
    $id = ordPlace($c, [$item])->assertCreated()->json('data.id');
    ordSandbox(ordPay($c, $id)->json('data.next.url'), 'approve')->assertOk();

    return $id;
}

function domRow(string $fqdn): object
{
    return DB::table('domains')->where('fqdn', $fqdn)->first();
}

function domOp(string $fqdn, string $action): ?object
{
    return DB::table('domain_operations')->where(['fqdn' => $fqdn, 'action' => $action])->orderByDesc('created_at')->first();
}

/** Run everything that is due, moving the clock so polls and retries come up. */
function domTick(int $times = 1, int $seconds = 120): void
{
    for ($i = 0; $i < $times; $i++) {
        test()->travel($seconds)->seconds();
        app(DomainOperations::class)->dispatchDue();
    }
}

/** Register a domain through a real order, to the point where the registrar has confirmed it. */
function domActive(array $c, FakeRegistrar $reg, string $name = 'rahman-live.com'): object
{
    $reg->readsUntilVisible = 0;
    domOrder($c, ['kind' => 'domain_register', 'domain' => $name, 'years' => 1]);
    domTick(2);

    return domRow($name);
}
