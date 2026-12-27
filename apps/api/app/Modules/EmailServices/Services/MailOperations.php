<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Modules\EmailServices\Jobs\RunMailOperation;
use App\Modules\EmailServices\Mailbox\MailboxFactory;
use App\Modules\EmailServices\Mailbox\MailboxHttp;
use App\Modules\EmailServices\Mailbox\MailboxProviderAdapter;
use App\Modules\EmailServices\Mailbox\MailException;
use App\Modules\Providers\Models\ProviderAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Every change on the mailbox platform is a row in mail_operations: stored first (idempotent by key), run by a queued job, one
 * step at a time. A change counts as done only when the platform's own read-back shows it, and local state follows what the
 * platform confirmed:
 *
 *   domain_create, mailbox_create, mailbox_suspend/unsuspend, mailbox_quota, mailbox_delete, migration_create/delete:
 *        submit ─► confirm (read the object back)
 *   mailbox_password, spam_apply: the platform has no read-back for these; they count as done when it reports success.
 *
 * A change whose outcome is unknown (timeout after sending) is never sent again unless it is idempotent: the runner reads the object
 * back ("reconcile") and, if that does not settle it, hands the case to staff as needs_review. Passwords travel only as encrypted
 * operation params and are wiped as soon as the operation ends; they are redacted from every log.
 */
final class MailOperations
{
    /** Actions that are safe to simply send again after an ambiguous outcome. */
    private const REPLAYABLE = ['domain_sync', 'mailbox_sync', 'mailbox_suspend', 'mailbox_unsuspend', 'mailbox_quota', 'mailbox_password', 'spam_apply', 'mailbox_delete', 'domain_delete', 'migration_delete'];

    /** action → capability that must be true */
    private const FEATURE = ['domain_create' => 'domains', 'domain_delete' => 'domains', 'domain_sync' => null, 'mailbox_create' => 'mailboxes', 'mailbox_suspend' => 'suspend', 'mailbox_unsuspend' => 'suspend',
        'mailbox_password' => 'password', 'mailbox_quota' => 'quota', 'mailbox_delete' => 'mailboxes', 'mailbox_sync' => null, 'spam_apply' => 'spam', 'migration_create' => 'migration', 'migration_delete' => 'migration'];

    private const SECRET_PARAMS = ['password_enc', 'source_password_enc'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $params
     * @param  array{type:string, id:string}|null  $actor
     */
    public function enqueue(object $domain, string $action, array $params = [], ?object $mailbox = null, ?string $key = null, ?array $actor = null): object
    {
        $key ??= "{$action}:".($mailbox->id ?? $domain->id).':'.bin2hex(random_bytes(8));
        if ($existing = DB::table('mail_operations')->where('idempotency_key', $key)->first()) {
            return $existing;
        }
        $account = $domain->provider_account_id ? ProviderAccount::query()->with('provider')->find($domain->provider_account_id) : null;
        if (! $account || $account->status !== 'active' || ! MailboxFactory::supports((string) $account->provider?->adapter)) {
            throw ApiException::make('email.not_managed', 'This email service is set up by our team, not an automated mail platform. Open a support ticket and we will make the change.', 409);
        }
        $feature = self::FEATURE[$action] ?? null;
        if ($feature !== null && ! (MailboxFactory::for($account)->capabilities()[$feature] ?? false)) {
            throw ApiException::make('email.unsupported', 'This change is not available on the mail platform this domain uses. Open a support ticket and our team will help.', 422);
        }
        $id = strtolower((string) Str::ulid());
        DB::table('mail_operations')->insert([
            'id' => $id, 'mail_domain_id' => $domain->id, 'mailbox_id' => $mailbox?->id, 'organization_id' => $domain->organization_id, 'provider_account_id' => $account->id,
            'subject' => $mailbox ? $mailbox->local_part.'@'.$domain->domain : $domain->domain, 'action' => $action, 'params' => json_encode($params), 'status' => 'queued', 'phase' => 'submit',
            'idempotency_key' => $key, 'requested_by_type' => $actor['type'] ?? null, 'requested_by_id' => $actor['id'] ?? null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::afterCommit(fn () => RunMailOperation::dispatch($id));

        return DB::table('mail_operations')->where('id', $id)->first();
    }

    /** Re-dispatch operations whose retry or poll time has come (a delayed job may have been lost). */
    public function dispatchDue(): int
    {
        $ids = DB::table('mail_operations')->where(fn ($q) => $q->whereIn('status', ['queued', 'waiting'])->where(fn ($w) => $w->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->where('updated_at', '<', now()->subSeconds(20))
            ->orWhere(fn ($w) => $w->where('status', 'running')->where('updated_at', '<', now()->subMinutes(15))))->limit(200)->pluck('id');
        foreach ($ids as $id) {
            DB::table('mail_operations')->where('id', $id)->where('status', 'running')->update(['status' => 'queued', 'next_attempt_at' => null, 'updated_at' => now()]);
            RunMailOperation::dispatch($id);
        }

        return $ids->count();
    }

    /** Staff: send a failed or reviewed operation round again. */
    public function retry(string $id): void
    {
        $op = DB::table('mail_operations')->where('id', $id)->first();
        if (! $op || ! in_array($op->status, ['failed', 'needs_review'], true)) {
            throw ApiException::make('email.operation_state', 'Only failed operations or ones waiting for review can be retried.', 409);
        }
        if (! in_array($op->action, self::REPLAYABLE, true) && $op->status === 'needs_review') {
            throw ApiException::make('email.operation_state', 'Check the mail platform first. If the change was applied use "Re-check"; if it was not, abandon this and ask the customer to repeat it.', 409);
        }
        if (in_array($op->action, ['mailbox_create', 'mailbox_password', 'migration_create'], true) && ! $this->hasSecret($op)) {
            throw ApiException::make('email.secret_gone', 'The password for this change was discarded when it ended. The customer needs to submit it again.', 409);
        }
        DB::table('mail_operations')->where('id', $id)->update(['status' => 'queued', 'phase' => 'submit', 'attempts' => 0, 'polls' => 0, 'error' => null, 'error_kind' => null, 'next_attempt_at' => null, 'finished_at' => null, 'updated_at' => now()]);
        RunMailOperation::dispatch($id);
    }

    /** Staff: read the object back again without sending anything. Only for changes that have a read-back. */
    public function recheck(string $id): void
    {
        $op = DB::table('mail_operations')->where('id', $id)->first();
        if (! $op || ! in_array($op->status, ['needs_review', 'failed'], true) || ! in_array($op->action, ['domain_create', 'mailbox_create', 'mailbox_suspend', 'mailbox_unsuspend', 'mailbox_quota', 'mailbox_delete', 'domain_delete', 'migration_create', 'migration_delete'], true)) {
            throw ApiException::make('email.operation_state', 'Only an unconfirmed change that the platform can be asked about can be re-checked.', 409);
        }
        DB::table('mail_operations')->where('id', $id)->update(['status' => 'queued', 'phase' => 'confirm', 'polls' => 0, 'error' => null, 'error_kind' => null, 'finished_at' => null,
            'created_at' => DB::raw("GREATEST(created_at, now() - interval '10 minutes')"), 'next_attempt_at' => null, 'updated_at' => now()]);
        RunMailOperation::dispatch($id);
    }

    /** Staff checked the platform by hand and decided the change did not happen. */
    public function abandon(string $id, string $note): void
    {
        $op = DB::table('mail_operations')->where('id', $id)->first();
        if (! $op || ! in_array($op->status, ['needs_review', 'failed'], true)) {
            throw ApiException::make('email.operation_state', 'Only failed operations or ones waiting for review can be abandoned.', 409);
        }
        DB::table('mail_operations')->where('id', $id)->update(['status' => 'cancelled', 'error' => $note, 'finished_at' => now(), 'updated_at' => now()]);
        $this->wipeSecrets($op);
        $op = DB::table('mail_operations')->where('id', $id)->first();
        $this->afterFailure($op, 'Our team confirmed on the mail platform that this was not applied: '.$note);
        $this->audit->record('email.operation_abandoned', null, null, ['operation' => $id, 'subject' => $op->subject, 'note' => $note]);
    }

    public function run(string $id): void
    {
        $op = DB::transaction(function () use ($id) {
            $op = DB::table('mail_operations')->where('id', $id)->lockForUpdate()->first();
            if (! $op || ! in_array($op->status, ['queued', 'waiting'], true) || ($op->next_attempt_at && CarbonImmutable::parse($op->next_attempt_at)->isFuture())) {
                return null;
            }
            $polling = in_array($op->phase, ['confirm', 'reconcile'], true);
            DB::table('mail_operations')->where('id', $id)->update(['status' => 'running', 'started_at' => $op->started_at ?? now(), 'attempts' => $op->attempts + ($polling ? 0 : 1),
                'polls' => $op->polls + ($polling ? 1 : 0), 'next_attempt_at' => null, 'updated_at' => now()]);

            return DB::table('mail_operations')->where('id', $id)->first();
        });
        if (! $op) {
            return;
        }
        MailboxHttp::$operationId = $op->id;
        MailboxHttp::$attempt = (int) $op->attempts;
        try {
            $account = ProviderAccount::query()->with('provider')->find($op->provider_account_id);
            if (! $account || $account->status !== 'active') {
                throw MailException::config('The mail platform account is disabled or missing.');
            }
            $out = $this->execute($op, MailboxFactory::for($account));
            $out['status'] === 'done' ? $this->succeed($op, $out['result'] ?? []) : $this->wait($op, (string) $out['phase'], (int) ($out['seconds'] ?? 15));
        } catch (MailException $e) {
            $this->handle($op, $e);
        } catch (ApiException $e) {
            $this->fail($op, $e->getMessage(), 'permanent');
        } catch (Throwable $e) {
            report($e);
            $this->fail($op, 'Unexpected error: '.Str::limit($e->getMessage(), 200, ''), 'config');
        } finally {
            MailboxHttp::$operationId = null;
        }
    }

    /** @return array{status:'done', result?:array<string,mixed>}|array{status:'wait', phase:string, seconds:int} */
    private function execute(object $op, MailboxProviderAdapter $a): array
    {
        $p = (array) json_decode((string) $op->params, true);
        $domain = DB::table('mail_domains')->where('id', $op->mail_domain_id)->first() ?? throw MailException::permanent('The domain no longer exists.');
        $box = $op->mailbox_id ? DB::table('mailboxes')->where('id', $op->mailbox_id)->first() : null;
        $addr = $box ? $box->local_part.'@'.$domain->domain : null;
        $confirming = in_array($op->phase, ['confirm', 'reconcile'], true);

        switch ($op->action) {
            case 'domain_create':
                if (! $confirming) {
                    $exists = $a->readDomain($domain->domain) !== null;
                    if ($exists && (int) $op->attempts <= 1) {
                        // first attempt: it was there before us (a later attempt may be finishing our own earlier, interrupted one)
                        throw MailException::permanent('This domain already exists on the mail platform and was not created by us. Our team must check it before it can be used.');
                    }
                    $a->createDomain($domain->domain, $this->limits($domain));
                    if (! $a->readDkim($domain->domain, (string) ($domain->dkim_selector ?: 'nelsis'))) {
                        $a->createDkim($domain->domain, (string) ($domain->dkim_selector ?: 'nelsis'), 2048);
                    }
                }
                $d = $a->readDomain($domain->domain);
                $k = $a->readDkim($domain->domain, (string) ($domain->dkim_selector ?: 'nelsis'));

                return $d && $k ? ['status' => 'done', 'result' => ['dkim' => $k]] : $this->pending($op);

            case 'domain_delete':
                $a->deleteDomain($domain->domain);

                return $a->readDomain($domain->domain) === null ? ['status' => 'done', 'result' => []] : $this->pending($op);

            case 'domain_sync':
                return ['status' => 'done', 'result' => app(MailSync::class)->pullDomain($domain, $a)];

            case 'mailbox_create':
                $box ?? throw MailException::permanent('The mailbox no longer exists.');
                if (! $confirming) {
                    $exists = $a->readMailbox($addr) !== null;
                    if ($exists && (int) $op->attempts <= 1) {
                        throw MailException::permanent('A mailbox with this address already exists on the mail platform and was not created by us. Our team must check it first.');
                    }
                    if (! $exists) {
                        $a->createMailbox(['domain' => $domain->domain, 'local_part' => $box->local_part, 'name' => (string) ($box->display_name ?: $box->local_part), 'password' => $this->secret($p, 'password_enc'),
                            'quota_mb' => (int) $box->quota_mb, 'force_password_change' => (bool) ($p['force_change'] ?? false)]);
                    }
                }
                $m = $a->readMailbox($addr);

                return $m && $m['active'] ? ['status' => 'done', 'result' => ['mailbox' => $m]] : $this->pending($op);

            case 'mailbox_suspend':
            case 'mailbox_unsuspend':
                $want = $op->action === 'mailbox_unsuspend';
                if (! $confirming) {
                    $a->setMailboxActive($addr, $want);
                }
                $m = $a->readMailbox($addr) ?? throw MailException::permanent('The mailbox does not exist on the mail platform.');

                return $m['active'] === $want ? ['status' => 'done', 'result' => ['active' => $want]] : $this->pending($op);

            case 'mailbox_password':
                $a->setPassword($addr, $this->secret($p, 'password_enc'), (bool) ($p['force_change'] ?? false));

                return ['status' => 'done', 'result' => ['verified' => false]]; // the platform has no way to read a password back

            case 'mailbox_quota':
                $want = (int) $p['quota_mb'];
                if (! $confirming) {
                    $a->setQuota($addr, $want);
                }
                $m = $a->readMailbox($addr) ?? throw MailException::permanent('The mailbox does not exist on the mail platform.');

                return $m['quota_mb'] === $want ? ['status' => 'done', 'result' => ['quota_mb' => $want]] : $this->pending($op);

            case 'mailbox_delete':
                $a->deleteMailbox($addr);

                return $a->readMailbox($addr) === null ? ['status' => 'done', 'result' => []] : $this->pending($op);

            case 'mailbox_sync':
                return ['status' => 'done', 'result' => app(MailSync::class)->pullMailbox($domain, $box ?? throw MailException::permanent('The mailbox no longer exists.'), $a)];

            case 'spam_apply':
                return ['status' => 'done', 'result' => app(MailSettings::class)->applyToPlatform($domain, $a, $p)];

            case 'migration_create':
                $mig = DB::table('mail_migrations')->where('id', $p['migration_id'] ?? '')->first() ?? throw MailException::permanent('The migration no longer exists.');
                $match = fn () => collect($a->readSyncJobs($addr))->first(fn ($j) => strcasecmp($j['host'], $mig->source_host) === 0 && strcasecmp($j['user'], $mig->source_user) === 0);
                if (! $confirming) {
                    if ($match() && (int) $op->attempts <= 1) {
                        throw MailException::permanent('A migration from this source into this mailbox already exists.');
                    }
                    $match() ?: $a->createSyncJob($addr, ['host' => $mig->source_host, 'port' => (int) $mig->source_port, 'user' => $mig->source_user, 'password' => $this->secret($p, 'source_password_enc'),
                        'encryption' => $mig->encryption, 'interval_minutes' => (int) $mig->interval_minutes, 'delete_from_source' => (bool) $mig->delete_from_source]);
                }
                $job = $match();

                return $job ? ['status' => 'done', 'result' => ['ref' => $job['ref']]] : $this->pending($op);

            case 'migration_delete':
                $mig = DB::table('mail_migrations')->where('id', $p['migration_id'] ?? '')->first();
                if ($mig && $mig->provider_ref) {
                    $a->deleteSyncJob((string) $mig->provider_ref);
                }

                return ['status' => 'done', 'result' => ['removed' => true]];
        }
        throw MailException::config("Unknown mail operation [{$op->action}].");
    }

    /** @return array{mailboxes: int, quota_mb: int, max_mailbox_mb: int, default_mailbox_mb: int, description: string} */
    private function limits(object $domain): array
    {
        $p = MailEntitlements::package($domain->service_id) ?? throw MailException::permanent('The service has no email package.');

        return ['mailboxes' => (int) $p->mailboxes_included, 'quota_mb' => (int) $p->storage_pool_mb, 'max_mailbox_mb' => (int) $p->max_mailbox_quota_mb, 'default_mailbox_mb' => (int) $p->storage_per_mailbox_mb,
            'description' => 'NELSIS CLOUD '.$domain->organization_id];
    }

    /** @param array<string, mixed> $p */
    private function secret(array $p, string $key): string
    {
        if (empty($p[$key])) {
            throw MailException::permanent('The password for this change is no longer stored. Submit it again.');
        }

        return Crypt::decryptString((string) $p[$key]);
    }

    /** @return array{status:'wait', phase:string, seconds:int} */
    private function pending(object $op): array
    {
        $limit = (int) config('nelsis.email.confirm_deadline.default', 1800);
        if (CarbonImmutable::parse($op->created_at)->addSeconds($limit)->isPast() || ($op->phase === 'reconcile' && (int) $op->polls >= 4)) {
            throw MailException::ambiguous('The mail platform has not confirmed this within the expected time.');
        }

        return ['status' => 'wait', 'phase' => $op->phase === 'reconcile' ? 'reconcile' : 'confirm', 'seconds' => $this->poll((int) $op->polls)];
    }

    private function poll(int $n): int
    {
        $steps = (array) config('nelsis.email.poll_seconds');

        return (int) ($steps[min($n, count($steps) - 1)] ?? 30);
    }

    private function wait(object $op, string $phase, int $seconds): void
    {
        DB::table('mail_operations')->where('id', $op->id)->update(['status' => 'waiting', 'phase' => $phase, 'next_attempt_at' => now()->addSeconds($seconds), 'updated_at' => now()]);
        RunMailOperation::dispatch($op->id)->delay(now()->addSeconds($seconds));
    }

    private function handle(object $op, MailException $e): void
    {
        $max = (int) config('nelsis.email.max_attempts', 5);
        $replay = in_array($op->action, self::REPLAYABLE, true);
        if ($e->kind === 'ambiguous' && ! $replay) {
            $stuck = $op->phase === 'reconcile' && (int) $op->polls >= 4 || str_contains($e->getMessage(), 'expected time');
            if ($stuck) {
                $this->fail($op, $e->getMessage().' Check the mail platform and resolve this by hand.', 'ambiguous', 'needs_review');

                return;
            }
            DB::table('mail_operations')->where('id', $op->id)->update(['status' => 'waiting', 'phase' => 'reconcile', 'next_attempt_at' => now()->addSeconds(30 * (1 + (int) $op->polls)), 'error' => $e->getMessage(), 'error_kind' => 'ambiguous', 'updated_at' => now()]);

            return;
        }
        if ($e->kind === 'transient' || $e->kind === 'ambiguous') {
            $limited = $e->httpStatus === 429;
            $attempts = (int) $op->attempts - ($limited ? 1 : 0);
            if (! $limited && $attempts >= $max) {
                $this->fail($op, $e->getMessage(), 'transient');

                return;
            }
            $delays = (array) config('nelsis.email.retry_delays');
            $delay = $e->retryAfter ?? (int) ($delays[min(max($attempts - 1, 0), count($delays) - 1)] ?? 60);
            DB::table('mail_operations')->where('id', $op->id)->update(['status' => 'queued', 'phase' => $op->phase === 'submit' ? 'submit' : $op->phase, 'attempts' => max($attempts, 0), 'next_attempt_at' => now()->addSeconds($delay),
                'error' => Str::limit($e->getMessage(), 500, ''), 'error_kind' => 'transient', 'updated_at' => now()]);
            RunMailOperation::dispatch($op->id)->delay(now()->addSeconds($delay));

            return;
        }
        $this->fail($op, $e->getMessage(), $e->kind);
    }

    private function fail(object $op, string $message, string $kind, string $status = 'failed'): void
    {
        DB::table('mail_operations')->where('id', $op->id)->update(['status' => $status, 'error' => Str::limit($message, 1000, ''), 'error_kind' => $kind, 'finished_at' => now(), 'updated_at' => now()]);
        $this->wipeSecrets($op);
        $op = DB::table('mail_operations')->where('id', $op->id)->first();
        $this->audit->record('email.operation_'.$status, null, null, ['operation' => $op->id, 'action' => $op->action, 'subject' => $op->subject, 'error' => Str::limit($message, 300, '')], ['kind' => $kind]);
        $this->afterFailure($op, $message);
    }

    /** @param array<string, mixed> $result */
    private function succeed(object $op, array $result): void
    {
        DB::transaction(function () use ($op, $result) {
            DB::table('mail_operations')->where('id', $op->id)->update(['status' => 'succeeded', 'result' => json_encode($result), 'error' => null, 'error_kind' => null, 'finished_at' => now(), 'updated_at' => now()]);
            $this->apply(DB::table('mail_operations')->where('id', $op->id)->first(), $result);
        });
        $this->wipeSecrets($op);
        $op = DB::table('mail_operations')->where('id', $op->id)->first();
        $this->audit->record('email.operation_succeeded', null, null, ['operation' => $op->id, 'action' => $op->action, 'subject' => $op->subject]);
        $this->afterSuccess($op);
    }

    /** Local state follows what the platform confirmed. @param array<string, mixed> $r */
    private function apply(object $op, array $r): void
    {
        $p = (array) json_decode((string) $op->params, true);
        switch ($op->action) {
            case 'domain_create':
                $k = (array) ($r['dkim'] ?? []);
                $d = DB::table('mail_domains')->where('id', $op->mail_domain_id)->first();
                DB::table('mail_domains')->where('id', $op->mail_domain_id)->update(['provider_ref' => $op->subject, 'provider_state' => 'active', 'provider_error' => null, 'dkim_selector' => $k['selector'] ?? $d?->dkim_selector,
                    'dkim_public_key' => $k['public_key'] ?? $d?->dkim_public_key, 'provider_synced_at' => now(), 'status' => $d && $d->ownership_status === 'verified' ? 'active' : ($d->status ?? 'pending_verification'), 'updated_at' => now()]);
                break;
            case 'domain_delete':
                DB::table('mail_domains')->where('id', $op->mail_domain_id)->delete();
                break;
            case 'mailbox_create':
                DB::table('mailboxes')->where('id', $op->mailbox_id)->update(['status' => 'active', 'provider_ref' => $op->subject, 'error' => null, 'password_changed_at' => now(), 'force_password_change' => (bool) ($p['force_change'] ?? false), 'updated_at' => now()]);
                break;
            case 'mailbox_suspend':
                DB::table('mailboxes')->where('id', $op->mailbox_id)->update(['status' => 'suspended', 'suspended_at' => now(), 'updated_at' => now()]);
                break;
            case 'mailbox_unsuspend':
                DB::table('mailboxes')->where('id', $op->mailbox_id)->update(['status' => 'active', 'suspended_at' => null, 'error' => null, 'updated_at' => now()]);
                break;
            case 'mailbox_password':
                DB::table('mailboxes')->where('id', $op->mailbox_id)->update(['password_changed_at' => now(), 'force_password_change' => (bool) ($p['force_change'] ?? false), 'updated_at' => now()]);
                break;
            case 'mailbox_quota':
                DB::table('mailboxes')->where('id', $op->mailbox_id)->update(['quota_mb' => (int) $p['quota_mb'], 'quota_alert_pct' => 0, 'updated_at' => now()]);
                break;
            case 'mailbox_delete':
                DB::table('mailboxes')->where('id', $op->mailbox_id)->delete();
                break;
            case 'spam_apply':
                if (! empty($p['domain_settings'])) {
                    DB::table('mail_domains')->where('id', $op->mail_domain_id)->update(['spam_level' => $p['domain_settings']['spam_level'], 'phishing_protection' => (bool) $p['domain_settings']['phishing_protection'],
                        'allow_senders' => json_encode($p['domain_settings']['allow_senders']), 'block_senders' => json_encode($p['domain_settings']['block_senders']), 'updated_at' => now()]);
                }
                break;
            case 'migration_create':
                DB::table('mail_migrations')->where('id', $p['migration_id'])->update(['provider_ref' => (string) $r['ref'], 'status' => 'idle', 'last_message' => 'Waiting for the first synchronisation.', 'updated_at' => now()]);
                break;
            case 'migration_delete':
                DB::table('mail_migrations')->where('id', $p['migration_id'])->delete();
                break;
        }
    }

    private function afterSuccess(object $op): void
    {
        if ($op->action === 'mailbox_create' && $op->mailbox_id) {
            // a new mailbox inherits the domain's spam level
            $d = DB::table('mail_domains')->where('id', $op->mail_domain_id)->first();
            $b = DB::table('mailboxes')->where('id', $op->mailbox_id)->first();
            if ($d && $b) {
                try {
                    $this->enqueue($d, 'spam_apply', ['mailbox_id' => $b->id], $b, 'spam_apply:new:'.$b->id);
                } catch (ApiException) {
                    // the platform may not offer it; the mailbox itself works
                }
            }
        }
    }

    private function afterFailure(object $op, string $message): void
    {
        $short = Str::limit($message, 400, '');
        switch ($op->action) {
            case 'domain_create':
                DB::table('mail_domains')->where('id', $op->mail_domain_id)->update(['provider_state' => 'error', 'provider_error' => $short, 'updated_at' => now()]);
                break;
            case 'mailbox_create':
                DB::table('mailboxes')->where('id', $op->mailbox_id)->update(['status' => 'error', 'error' => $short, 'updated_at' => now()]);
                break;
            case 'mailbox_delete':
            case 'domain_delete':
                $op->action === 'mailbox_delete'
                    ? DB::table('mailboxes')->where('id', $op->mailbox_id)->where('status', 'deleting')->update(['status' => 'error', 'error' => $short, 'updated_at' => now()])
                    : DB::table('mail_domains')->where('id', $op->mail_domain_id)->where('status', 'deleting')->update(['status' => 'error', 'provider_error' => $short, 'updated_at' => now()]);
                break;
            case 'migration_create':
                $p = (array) json_decode((string) $op->params, true);
                DB::table('mail_migrations')->where('id', $p['migration_id'] ?? '')->update(['status' => 'failed', 'last_message' => $short, 'updated_at' => now()]);
                break;
        }
    }

    private function hasSecret(object $op): bool
    {
        $p = (array) json_decode((string) $op->params, true);

        return ! empty($p['password_enc']) || ! empty($p['source_password_enc']);
    }

    private function wipeSecrets(object $op): void
    {
        $p = (array) json_decode((string) DB::table('mail_operations')->where('id', $op->id)->value('params'), true);
        $changed = false;
        foreach (self::SECRET_PARAMS as $k) {
            if (array_key_exists($k, $p)) {
                unset($p[$k]);
                $changed = true;
            }
        }
        if ($changed) {
            DB::table('mail_operations')->where('id', $op->id)->update(['params' => json_encode($p)]);
        }
    }

    /** Encrypts a customer-supplied secret for an operation's params. */
    public static function seal(string $secret): string
    {
        return Crypt::encryptString($secret);
    }
}
