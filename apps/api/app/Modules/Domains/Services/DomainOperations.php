<?php

declare(strict_types=1);

namespace App\Modules\Domains\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Modules\Domains\Jobs\RunDomainOperation;
use App\Modules\Domains\Registrar\RegistrarAdapter;
use App\Modules\Domains\Registrar\RegistrarException;
use App\Modules\Domains\Registrar\RegistrarFactory;
use App\Modules\Domains\Registrar\RegistrarHttp;
use App\Modules\Orders\Services\Fulfilment;
use App\Modules\Providers\Models\ProviderAccount;
use App\Modules\Provisioning\Models\Service;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Every change at a registrar is a row in domain_operations: stored first (idempotent by key), run by a queued job, one
 * step at a time. An operation is "succeeded" only when the registrar's own read-back shows the result:
 *
 *   register / transfer_in / renew:  submit ─► confirm (read the domain until the registrar shows it registered / the expiry moved)
 *   set_* :                          apply ─► verify (read back where the registrar offers a read; lock has none and is trusted on HTTP success)
 *
 * Polling and registrar rate limits do not use up attempts; transient errors do (with backoff). A request whose outcome is
 * unknown (timeout after sending) is never sent again: the runner reads the domain back ("reconcile") and, if that does not
 * settle it, hands the case to staff as needs_review. Settings that are idempotent (name servers, privacy, lock…) are simply
 * re-applied.
 */
final class DomainOperations
{
    /** action → capability that must be true */
    public const FEATURE = ['register' => 'register', 'transfer_in' => 'transfer_in', 'renew' => 'renew', 'set_nameservers' => 'nameservers', 'set_lock' => 'lock',
        'set_privacy' => 'privacy', 'set_auto_renew' => 'auto_renew', 'set_dnssec' => 'dnssec', 'authorize_transfer_out' => 'auth_code_email', 'cancel_transfer' => 'transfer_cancel',
        'sync' => null, 'dns_publish' => 'dns'];

    private const REPLAYABLE = ['set_nameservers', 'set_lock', 'set_privacy', 'set_auto_renew', 'set_dnssec', 'authorize_transfer_out', 'sync', 'dns_publish', 'cancel_transfer'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $params
     * @param  array{type:string, id:string}|null  $actor
     */
    public function enqueue(object $domain, string $action, array $params = [], ?string $key = null, ?array $actor = null, ?string $batchId = null): object
    {
        $key ??= "{$action}:{$domain->id}:".bin2hex(random_bytes(8));
        if ($existing = DB::table('domain_operations')->where('idempotency_key', $key)->first()) {
            return $existing;
        }
        $account = $domain->registrar_account_id ? ProviderAccount::query()->with('provider')->find($domain->registrar_account_id) : null;
        if (! $account || ! RegistrarFactory::supports((string) $account->provider?->adapter)) {
            throw ApiException::make('domain.not_managed', 'This domain is handled by our domains team, not an automated registrar. Open a support ticket and we will make the change.', 409);
        }
        $feature = self::FEATURE[$action] ?? null;
        $caps = RegistrarFactory::for($account)->capabilities();
        $supported = $action === 'authorize_transfer_out' ? (($caps['auth_code_email'] ?? false) || ($caps['auth_code_returned'] ?? false)) : ($feature === null || ($caps[$feature] ?? false));
        if (! $supported) {
            throw ApiException::make('domain.unsupported', 'This change is not available through this domain’s registrar. Open a support ticket and our team will help.', 422);
        }
        $id = strtolower((string) Str::ulid());
        DB::table('domain_operations')->insert([
            'id' => $id, 'domain_id' => $domain->id, 'organization_id' => $domain->organization_id, 'registrar_account_id' => $account->id, 'batch_id' => $batchId,
            'fqdn' => $domain->fqdn, 'action' => $action, 'params' => json_encode($params), 'status' => 'queued', 'phase' => 'submit', 'attempts' => 0, 'polls' => 0, 'idempotency_key' => $key,
            'requested_by_type' => $actor['type'] ?? null, 'requested_by_id' => $actor['id'] ?? null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::afterCommit(fn () => RunDomainOperation::dispatch($id));

        return DB::table('domain_operations')->where('id', $id)->first();
    }

    /** Re-dispatch operations whose retry or poll time has come (a delayed job may have been lost). */
    public function dispatchDue(): int
    {
        $ids = DB::table('domain_operations')->where(fn ($q) => $q->whereIn('status', ['queued', 'waiting'])->where(fn ($w) => $w->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->where('updated_at', '<', now()->subSeconds(20))
            ->orWhere(fn ($w) => $w->where('status', 'running')->where('updated_at', '<', now()->subMinutes(15))))->limit(200)->pluck('id');
        foreach ($ids as $id) {
            DB::table('domain_operations')->where('id', $id)->where('status', 'running')->update(['status' => 'queued', 'next_attempt_at' => null, 'updated_at' => now()]);
            RunDomainOperation::dispatch($id);
        }

        return $ids->count();
    }

    /** Staff: send a failed or reviewed operation round again. */
    public function retry(string $id): void
    {
        $op = DB::table('domain_operations')->where('id', $id)->first();
        if (! $op || ! in_array($op->status, ['failed', 'needs_review'], true)) {
            throw ApiException::make('domain.operation_state', 'Only failed operations or ones waiting for review can be retried.', 409);
        }
        if (! in_array($op->action, self::REPLAYABLE, true) && $op->status === 'needs_review') {
            throw ApiException::make('domain.operation_state', 'Check the registrar first. If the domain was registered, use “Mark resolved”; if it was not, retry.', 409);
        }
        DB::table('domain_operations')->where('id', $id)->update(['status' => 'queued', 'phase' => 'submit', 'attempts' => 0, 'polls' => 0, 'error' => null, 'error_kind' => null, 'next_attempt_at' => null, 'finished_at' => null, 'updated_at' => now()]);
        RunDomainOperation::dispatch($id);
    }

    public function run(string $id): void
    {
        $op = DB::transaction(function () use ($id) {
            $op = DB::table('domain_operations')->where('id', $id)->lockForUpdate()->first();
            if (! $op || ! in_array($op->status, ['queued', 'waiting'], true) || ($op->next_attempt_at && CarbonImmutable::parse($op->next_attempt_at)->isFuture())) {
                return null;
            }
            $polling = in_array($op->phase, ['confirm', 'reconcile', 'verify'], true);
            DB::table('domain_operations')->where('id', $id)->update(['status' => 'running', 'started_at' => $op->started_at ?? now(), 'attempts' => $op->attempts + ($polling ? 0 : 1),
                'polls' => $op->polls + ($polling ? 1 : 0), 'next_attempt_at' => null, 'updated_at' => now()]);

            return DB::table('domain_operations')->where('id', $id)->first();
        });
        if (! $op) {
            return;
        }
        RegistrarHttp::$operationId = $op->id;
        RegistrarHttp::$attempt = (int) $op->attempts;
        try {
            $account = ProviderAccount::query()->with('provider')->find($op->registrar_account_id);
            if (! $account || $account->status !== 'active') {
                throw RegistrarException::config('The registrar account is disabled or missing.');
            }
            $out = $this->execute($op, RegistrarFactory::for($account));
            if ($out['status'] === 'done') {
                $this->succeed($op, $out['result'] ?? []);
            } else {
                $this->wait($op, (string) $out['phase'], (int) ($out['seconds'] ?? 15), $out['ref'] ?? null);
            }
        } catch (RegistrarException $e) {
            $this->handle($op, $e);
        } catch (ApiException $e) {
            $this->fail($op, $e->getMessage(), 'permanent');
        } catch (Throwable $e) {
            report($e);
            $this->fail($op, 'Unexpected error: '.Str::limit($e->getMessage(), 200, ''), 'config');
        } finally {
            RegistrarHttp::$operationId = null;
        }
    }

    /** @return array{status:'done', result?:array<string,mixed>}|array{status:'wait', phase:string, seconds:int, ref?:?string} */
    private function execute(object $op, RegistrarAdapter $a): array
    {
        $p = (array) json_decode((string) $op->params, true);
        $d = DB::table('domains')->where('id', $op->domain_id)->first() ?? throw RegistrarException::permanent('The domain no longer exists.');
        $fqdn = $op->fqdn;

        switch ($op->action) {
            case 'register':
            case 'transfer_in':
                $transfer = $op->action === 'transfer_in';
                if (in_array($op->phase, ['confirm', 'reconcile'], true)) {
                    return $this->confirmArrival($op, $a, $d, $transfer);
                }
                if (($snap = $a->read($fqdn)) && $snap['state'] === 'registered') {
                    return ['status' => 'done', 'result' => ['snapshot' => $snap, 'note' => 'The registrar already shows this domain as registered.']]; // staff or an earlier attempt did it
                }
                $contact = (array) DB::table('domain_contacts')->where(['domain_id' => $d->id, 'role' => 'registrant'])->first() ?: throw RegistrarException::permanent('The domain has no registrant contact.');
                $ref = $contact['registrar_contact_ref'] ?? null;
                if (! $ref) {
                    [$first, $last] = DomainRules::splitName((string) $contact['name']);
                    try {
                        $ref = $a->createContact(['first_name' => $first, 'last_name' => $last, 'organization' => $contact['organization'], 'email' => $contact['email'], 'phone' => $contact['phone'],
                            'line1' => $contact['line1'], 'city' => $contact['city'], 'region' => $contact['region'], 'postal_code' => $contact['postal_code'], 'country_code' => $contact['country_code']]);
                    } catch (RegistrarException $e) {
                        throw $e->kind === 'ambiguous' ? RegistrarException::transient($e->getMessage()) : $e; // a duplicate contact is harmless
                    }
                    DB::table('domain_contacts')->where('id', $contact['id'])->update(['registrar_contact_ref' => $ref, 'updated_at' => now()]);
                }
                if ($transfer) {
                    $code = isset($p['auth_code_enc']) ? Crypt::decryptString((string) $p['auth_code_enc']) : throw RegistrarException::permanent('No transfer authorisation code was supplied.');
                    $r = $a->transferIn($fqdn, $code, $ref, (bool) ($p['privacy'] ?? false), false);
                    unset($p['auth_code_enc']); // the registrar has it; we keep nothing
                    DB::table('domain_operations')->where('id', $op->id)->update(['params' => json_encode($p)]);
                    $this->wipeAuthCode($p);
                    DB::table('domains')->where('id', $d->id)->update(['transfer_ref' => $r['ref'], 'transfer_state' => $r['state'], 'transfer_message' => $r['description'], 'transfer_started_at' => now(), 'updated_at' => now()]);
                } else {
                    $r = $a->register($fqdn, $ref, (int) ($p['years'] ?? 1), (bool) ($p['privacy'] ?? false), false);
                }

                return ['status' => 'wait', 'phase' => 'confirm', 'seconds' => $this->poll(0), 'ref' => $r['ref']];

            case 'renew':
                $prev = $p['prev_expires_at'] ?? null;
                if (in_array($op->phase, ['confirm', 'reconcile'], true)) {
                    return $this->confirmRenewal($op, $a, $p);
                }
                $snap = $a->read($fqdn);
                if (! $snap || $snap['state'] !== 'registered') {
                    throw RegistrarException::permanent('The registrar does not show this domain as registered, so it cannot be renewed through them.');
                }
                if ($prev && $snap['expires_at'] && CarbonImmutable::parse($snap['expires_at'])->gt(CarbonImmutable::parse($prev)->addDays(30))) {
                    return ['status' => 'done', 'result' => ['snapshot' => $snap, 'note' => 'The registrar already shows the new expiry.']];
                }
                $a->renew($fqdn, (int) ($p['years'] ?? 1));

                return ['status' => 'wait', 'phase' => 'confirm', 'seconds' => $this->poll(0)];

            case 'set_nameservers':
                $want = array_values((array) ($p['nameservers'] ?? []));
                if (in_array($op->phase, ['verify'], true) === false) {
                    $a->setNameservers($fqdn, $want);
                }
                $have = $a->nameservers($fqdn);
                sort($have);
                $w = $want;
                sort($w);
                if ($have === $w) {
                    return ['status' => 'done', 'result' => ['nameservers' => $want]];
                }

                return ['status' => 'wait', 'phase' => 'verify', 'seconds' => $this->poll($op->polls)];

            case 'set_lock':
                $a->setLock($fqdn, (bool) $p['on']);

                return ['status' => 'done', 'result' => ['locked' => (bool) $p['on'], 'verified' => false]]; // no read-back exists: trusted on the registrar's success reply

            case 'set_privacy':
                $a->setPrivacy($fqdn, (bool) $p['on']);

                return $this->verifyFlag($a, $fqdn, 'privacy', (bool) $p['on']);

            case 'set_auto_renew':
                $a->setAutoRenew($fqdn, (bool) $p['on']);

                return $this->verifyFlag($a, $fqdn, 'auto_renew', (bool) $p['on']);

            case 'set_dnssec':
                $a->setDnssec($fqdn, (bool) $p['on']);

                return $a->dnssec($fqdn) === (bool) $p['on'] ? ['status' => 'done', 'result' => ['dnssec' => (bool) $p['on']]] : ['status' => 'wait', 'phase' => 'verify', 'seconds' => $this->poll($op->polls)];

            case 'authorize_transfer_out':
                $a->authorizeTransferOut($fqdn);

                return ['status' => 'done', 'result' => ['delivery' => ($a->capabilities()['auth_code_returned'] ?? false) ? 'returned' : 'registrar_email']];

            case 'cancel_transfer':
                $a->cancelTransfer($fqdn, (string) $d->transfer_ref);

                return ['status' => 'done', 'result' => ['cancelled' => true]];

            case 'sync':
                return ['status' => 'done', 'result' => app(DomainSync::class)->pull($d, $a)];

            case 'dns_publish':
                return ['status' => 'done', 'result' => app(DnsPublisher::class)->publish((string) $p['zone_id'], $a)];
        }
        throw RegistrarException::config("Unknown domain operation [{$op->action}].");
    }

    /** @return array<string, mixed> */
    private function confirmArrival(object $op, RegistrarAdapter $a, object $d, bool $transfer): array
    {
        $snap = $a->read($op->fqdn);
        if ($snap && $snap['state'] === 'registered' && $snap['expires_at']) {
            return ['status' => 'done', 'result' => ['snapshot' => $snap]];
        }
        if ($transfer && $d->transfer_ref && ($t = $a->transferStatus($op->fqdn, (string) $d->transfer_ref))) {
            DB::table('domains')->where('id', $d->id)->update(['transfer_state' => $t['state'], 'transfer_message' => $t['description'], 'updated_at' => now()]);
            if (in_array(strtolower($t['state']), ['cancelled', 'canceled', 'rejected', 'failed'], true)) {
                throw RegistrarException::permanent('The transfer was cancelled'.($t['description'] ? ': '.$t['description'] : '.'));
            }
        }

        return $this->pending($op, $transfer ? 'transfer_in' : 'register');
    }

    /** @param array<string, mixed> $p @return array<string, mixed> */
    private function confirmRenewal(object $op, RegistrarAdapter $a, array $p): array
    {
        $snap = $a->read($op->fqdn);
        $prev = isset($p['prev_expires_at']) ? CarbonImmutable::parse($p['prev_expires_at']) : null;
        if ($snap && $snap['expires_at'] && (! $prev || CarbonImmutable::parse($snap['expires_at'])->gt($prev->addDays(30)))) {
            return ['status' => 'done', 'result' => ['snapshot' => $snap]];
        }

        return $this->pending($op, 'renew');
    }

    /** @return array<string, mixed> */
    private function pending(object $op, string $kind): array
    {
        $limit = (int) (config('nelsis.domains.confirm_deadline')[$kind] ?? config('nelsis.domains.confirm_deadline.default'));
        if (CarbonImmutable::parse($op->created_at)->addSeconds($limit)->isPast() || ($op->phase === 'reconcile' && (int) $op->polls >= 4)) {
            throw RegistrarException::ambiguous('The registrar has not confirmed this within the expected time.');
        }

        return ['status' => 'wait', 'phase' => $op->phase === 'reconcile' ? 'reconcile' : 'confirm', 'seconds' => $this->poll($op->polls)];
    }

    /** @return array<string, mixed> */
    private function verifyFlag(RegistrarAdapter $a, string $fqdn, string $key, bool $want): array
    {
        $snap = $a->read($fqdn);
        if ($snap && ($snap[$key] ?? null) === $want) {
            return ['status' => 'done', 'result' => [$key => $want]];
        }

        return ['status' => 'wait', 'phase' => 'verify', 'seconds' => 20];
    }

    private function poll(int $n): int
    {
        $steps = (array) config('nelsis.domains.poll_seconds');

        return (int) ($steps[min($n, count($steps) - 1)] ?? 30);
    }

    /** @param array<string, mixed> $p */
    private function wipeAuthCode(array $p): void
    {
        $itemId = $p['order_item_id'] ?? null;
        if ($itemId) {
            DB::table('order_items')->where('id', $itemId)->update(['config' => DB::raw("COALESCE(config::jsonb, '{}'::jsonb) - 'auth_code_enc'")]);
        }
    }

    private function wait(object $op, string $phase, int $seconds, ?string $ref): void
    {
        $deadline = $this->deadline($op);
        if ($deadline->isPast() && in_array($phase, ['verify'], true)) {
            $this->fail($op, 'The registrar did not show the change within the expected time. Check it with the registrar.', 'ambiguous', 'needs_review');

            return;
        }
        DB::table('domain_operations')->where('id', $op->id)->update(['status' => 'waiting', 'phase' => $phase, 'next_attempt_at' => now()->addSeconds($seconds),
            'registrar_ref' => $ref ?? $op->registrar_ref, 'updated_at' => now()]);
        RunDomainOperation::dispatch($op->id)->delay(now()->addSeconds($seconds));
    }

    private function deadline(object $op): CarbonImmutable
    {
        $limit = (int) (config('nelsis.domains.confirm_deadline')[$op->action] ?? config('nelsis.domains.confirm_deadline.default'));

        return CarbonImmutable::parse($op->created_at)->addSeconds($limit);
    }

    private function handle(object $op, RegistrarException $e): void
    {
        $max = (int) config('nelsis.domains.max_attempts', 5);
        $replay = in_array($op->action, self::REPLAYABLE, true);
        if ($e->kind === 'ambiguous' && ! $replay) {
            // Outcome unknown: read the domain back a few times, never send it again.
            $stuck = $op->phase === 'reconcile' && (int) $op->polls >= 4 || str_contains($e->getMessage(), 'expected time');
            if ($stuck) {
                $this->fail($op, $e->getMessage().' Check the domain with the registrar and resolve this by hand.', 'ambiguous', 'needs_review');

                return;
            }
            DB::table('domain_operations')->where('id', $op->id)->update(['status' => 'waiting', 'phase' => 'reconcile', 'next_attempt_at' => now()->addSeconds(30 * (1 + (int) $op->polls)), 'error' => $e->getMessage(), 'error_kind' => 'ambiguous', 'updated_at' => now()]);

            return;
        }
        if ($e->kind === 'transient' || $e->kind === 'ambiguous') {
            $limited = $e->httpStatus === 429;
            $attempts = (int) $op->attempts - ($limited ? 1 : 0);
            if (! $limited && $attempts >= $max) {
                $this->fail($op, $e->getMessage(), 'transient');

                return;
            }
            $delays = (array) config('nelsis.domains.retry_delays');
            $delay = $e->retryAfter ?? (int) ($delays[min(max($attempts - 1, 0), count($delays) - 1)] ?? 60);
            DB::table('domain_operations')->where('id', $op->id)->update(['status' => 'queued', 'phase' => $op->phase === 'submit' ? 'submit' : $op->phase, 'attempts' => max($attempts, 0), 'next_attempt_at' => now()->addSeconds($delay),
                'error' => Str::limit($e->getMessage(), 500, ''), 'error_kind' => 'transient', 'updated_at' => now()]);
            RunDomainOperation::dispatch($op->id)->delay(now()->addSeconds($delay));

            return;
        }
        $this->fail($op, $e->getMessage(), $e->kind);
    }

    private function fail(object $op, string $message, string $kind, string $status = 'failed'): void
    {
        DB::table('domain_operations')->where('id', $op->id)->update(['status' => $status, 'error' => Str::limit($message, 1000, ''), 'error_kind' => $kind, 'finished_at' => now(), 'updated_at' => now()]);
        $op = DB::table('domain_operations')->where('id', $op->id)->first();
        $this->audit->record('domain.operation_'.$status, null, null, ['operation' => $op->id, 'action' => $op->action, 'domain' => $op->fqdn, 'error' => Str::limit($message, 300, '')], ['kind' => $kind]);
        $this->afterFailure($op, $message);
    }

    /** @param array<string, mixed> $result */
    private function succeed(object $op, array $result): void
    {
        DB::transaction(function () use ($op, $result) {
            DB::table('domain_operations')->where('id', $op->id)->update(['status' => 'succeeded', 'result' => json_encode($result), 'error' => null, 'error_kind' => null, 'finished_at' => now(), 'updated_at' => now()]);
            $this->apply(DB::table('domain_operations')->where('id', $op->id)->first(), $result);
        });
        $op = DB::table('domain_operations')->where('id', $op->id)->first();
        $this->audit->record('domain.operation_succeeded', null, null, ['operation' => $op->id, 'action' => $op->action, 'domain' => $op->fqdn]);
        $this->afterSuccess($op, $result);
    }

    /** Local state follows what the registrar confirmed. @param array<string, mixed> $r */
    private function apply(object $op, array $r): void
    {
        $p = (array) json_decode((string) $op->params, true);
        $upd = ['updated_at' => now()];
        $snap = $r['snapshot'] ?? null;
        switch ($op->action) {
            case 'register':
            case 'transfer_in':
                $upd += ['registrar_ref' => $snap['ref'] ?? null, 'registrar_state' => $snap['raw_state'] ?? null, 'expires_at' => $snap['expires_at'] ?? null, 'registered_at' => now(),
                    'privacy' => (bool) ($snap['privacy'] ?? ($p['privacy'] ?? false)), 'registrar_synced_at' => now(), 'sync_error' => null];
                if ($op->action === 'transfer_in') {
                    $upd += ['transfer_state' => 'completed', 'transfer_message' => null];
                }
                break;
            case 'renew':
                $upd += ['expires_at' => $snap['expires_at'] ?? null, 'last_renewed_at' => now(), 'registrar_state' => $snap['raw_state'] ?? null, 'registrar_synced_at' => now(), 'sync_error' => null];
                break;
            case 'set_nameservers':
                $upd['nameservers'] = json_encode($r['nameservers'] ?? []);
                break;
            case 'set_lock':
                $upd['locked'] = (bool) $p['on'];
                break;
            case 'set_privacy':
                $upd['privacy'] = (bool) $p['on'];
                break;
            case 'set_auto_renew':
                $upd['auto_renew'] = (bool) $p['on'];
                break;
            case 'set_dnssec':
                $upd['dnssec'] = (bool) $p['on'];
                break;
            case 'authorize_transfer_out':
                $upd += ['locked' => false, 'transfer_out_authorized_at' => now()];
                break;
            case 'cancel_transfer':
                $upd += ['transfer_state' => 'cancelled'];
                break;
        }
        if (count($upd) > 1) {
            DB::table('domains')->where('id', $op->domain_id)->update($upd);
        }
        if (in_array($op->action, ['register', 'transfer_in'], true)) {
            DomainStateMachine::move($op->domain_id, 'active', 'registrar confirmed');
        }
        if ($op->action === 'renew') {
            $d = DB::table('domains')->where('id', $op->domain_id)->first();
            if (in_array($d->status, ['expired', 'expiring'], true)) {
                DomainStateMachine::move($op->domain_id, 'active', 'renewed');
            }
        }
    }

    /** @param array<string, mixed> $result */
    private function afterSuccess(object $op, array $result): void
    {
        $p = (array) json_decode((string) $op->params, true);
        $d = DB::table('domains')->where('id', $op->domain_id)->first();
        if (in_array($op->action, ['register', 'transfer_in'], true) && $d) {
            if ($d->service_id && ($svc = Service::query()->find($d->service_id)) && $svc->status !== 'active') {
                app(Fulfilment::class)->adapterCompleted($svc, $result['snapshot']['ref'] ?? null, null, ['registrar_ref' => $result['snapshot']['ref'] ?? null, 'expires_at' => $result['snapshot']['expires_at'] ?? null]);
            }
            // Pull name servers and the DNS zone now that the registrar has the domain.
            $this->enqueue($d, 'sync', [], "sync:{$d->id}:after:{$op->id}");
        }
        if ($op->action === 'renew' && ! empty($p['order_item_id'])) {
            app(Fulfilment::class)->renewalCompleted((string) $p['order_item_id']);
        }
    }

    private function afterFailure(object $op, string $message): void
    {
        $p = (array) json_decode((string) $op->params, true);
        $d = $op->domain_id ? DB::table('domains')->where('id', $op->domain_id)->first() : null;
        if (in_array($op->action, ['register', 'transfer_in'], true) && $d && $d->service_id) {
            $svc = Service::query()->find($d->service_id);
            if ($svc && $svc->status !== 'active') {
                $reason = $op->status === 'needs_review' ? 'The registrar has not confirmed the registration yet; our team is checking it.' : 'The registrar could not complete this: '.Str::limit($message, 240, '');
                app(Fulfilment::class)->adapterFailed($svc, $reason);
            }
            if ($op->action === 'transfer_in') {
                DB::table('domains')->where('id', $d->id)->update(['transfer_state' => 'failed', 'transfer_message' => Str::limit($message, 400, ''), 'updated_at' => now()]);
            }
        }
        if ($op->action === 'renew' && ! empty($p['order_item_id'])) {
            app(Fulfilment::class)->renewalFailed((string) $p['order_item_id'], 'The registrar could not renew this: '.Str::limit($message, 240, ''));
        }
        if ($op->action === 'dns_publish' && ! empty($p['zone_id'])) {
            DB::table('dns_zones')->where('id', $p['zone_id'])->update(['status' => 'pending', 'updated_at' => now()]);
        }
    }

    /** Queue one DNS reconcile per zone (changes made while one is waiting ride along on it). */
    public function queuePublish(string $zoneId): void
    {
        $z = DB::table('dns_zones')->where('id', $zoneId)->first();
        if (! $z || ! $z->domain_id || ! $z->provider_account_id) {
            return;
        }
        $pending = DB::table('domain_operations')->where('action', 'dns_publish')->where('status', 'queued')->where('params->zone_id', $zoneId)->exists();
        if ($pending) {
            return;
        }
        $d = DB::table('domains')->where('id', $z->domain_id)->first();
        if ($d && $d->registrar_account_id) {
            $this->enqueue($d, 'dns_publish', ['zone_id' => $zoneId]);
        }
    }
}
