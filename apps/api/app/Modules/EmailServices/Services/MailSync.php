<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Services;

use App\Modules\EmailServices\Mailbox\MailboxFactory;
use App\Modules\EmailServices\Mailbox\MailboxProviderAdapter;
use App\Modules\EmailServices\Mailbox\MailException;
use App\Modules\Providers\Models\ProviderAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reads the mailbox platform back: domain state, DKIM key, mailbox quota and usage, delivery queue, quarantine, migration progress.
 * Reads only: nothing here changes the platform. What the platform says replaces what we last stored; usage is never estimated.
 */
final class MailSync
{
    public function __construct(private readonly QuotaMonitor $quota, private readonly MailLifecycle $lifecycle) {}

    /** @return array<string, mixed> */
    public function pullDomain(object $domain, MailboxProviderAdapter $a): array
    {
        $d = $a->readDomain($domain->domain);
        if ($d === null) {
            if ($domain->provider_state === 'active') {
                DB::table('mail_domains')->where('id', $domain->id)->update(['provider_state' => 'error', 'provider_error' => 'The domain is no longer on the mail platform.', 'provider_synced_at' => now(), 'updated_at' => now()]);
            }

            return ['found' => false];
        }
        $upd = ['provider_synced_at' => now(), 'provider_error' => null, 'updated_at' => now()];
        if ($domain->provider_state === 'error' || $domain->provider_state === 'pending') {
            $upd['provider_state'] = 'active';
        }
        $k = $domain->dkim_selector ? $a->readDkim($domain->domain, $domain->dkim_selector) : null;
        if ($k && $k['public_key'] !== $domain->dkim_public_key) {
            $upd['dkim_public_key'] = $k['public_key']; // a rotated key: DNS must follow, and the next DNS check will say so
        }
        DB::table('mail_domains')->where('id', $domain->id)->update($upd);

        return ['found' => true, 'mailboxes' => $d['mailboxes'], 'bytes_used' => $d['bytes_used']];
    }

    /** @return array<string, mixed> */
    public function pullMailbox(object $domain, object $box, MailboxProviderAdapter $a): array
    {
        $m = $a->readMailbox($box->local_part.'@'.$domain->domain);
        if ($m === null) {
            if (in_array($box->status, ['active', 'suspended'], true)) {
                DB::table('mailboxes')->where('id', $box->id)->update(['status' => 'error', 'error' => 'The mailbox is no longer on the mail platform.', 'usage_synced_at' => now(), 'updated_at' => now()]);
            }

            return ['found' => false];
        }
        $upd = ['used_bytes' => $m['used_bytes'], 'message_count' => $m['messages'], 'usage_synced_at' => now(), 'updated_at' => now()];
        if ($m['quota_mb'] !== (int) $box->quota_mb && $m['quota_mb'] > 0 && $box->status !== 'provisioning') {
            $upd['error'] = 'The platform quota ('.$m['quota_mb'].' MB) differs from this mailbox’s allocation ('.$box->quota_mb.' MB).';
        } elseif ($box->status === 'error' && $m['active']) {
            $upd += ['status' => 'active', 'error' => null];
        } elseif ($box->error && str_starts_with((string) $box->error, 'The platform quota')) {
            $upd['error'] = null;
        }
        DB::table('mailboxes')->where('id', $box->id)->update($upd);
        $fresh = DB::table('mailboxes')->where('id', $box->id)->first();
        $this->quota->evaluate($fresh, $domain);

        return ['found' => true, 'used_bytes' => $m['used_bytes']];
    }

    /**
     * One pass over every mailbox platform account: domains, mailboxes, queue and quarantine, migrations, then DNS re-checks.
     *
     * @return array{accounts: int, domains: int, mailboxes: int, errors: int}
     */
    public function run(): array
    {
        $out = ['accounts' => 0, 'domains' => 0, 'mailboxes' => 0, 'errors' => 0];
        $accounts = ProviderAccount::query()->with('provider')->where('status', 'active')->whereHas('provider', fn ($q) => $q->where('type', 'mailbox_hosting'))->get();
        foreach ($accounts as $account) {
            if (! MailboxFactory::supports((string) $account->provider?->adapter)) {
                continue;
            }
            $out['accounts']++;
            try {
                $a = MailboxFactory::for($account);
                $q = ($a->capabilities()['queue'] ?? false) ? $a->queue() : null;
                $quarantined = 0;
                foreach (DB::table('mail_domains')->where('provider_account_id', $account->id)->where('provider_state', 'active')->get() as $domain) {
                    $out['domains']++;
                    try {
                        $this->pullDomain($domain, $a);
                        foreach (DB::table('mailboxes')->where('mail_domain_id', $domain->id)->whereIn('status', ['active', 'suspended'])->get() as $box) {
                            $out['mailboxes']++;
                            $this->pullMailbox($domain, $box, $a);
                            $this->pullMigrations($domain, $box, $a);
                        }
                        $count = ($a->capabilities()['quarantine'] ?? false) ? count($a->quarantine($domain->domain, 200)) : null;
                        $quarantined += (int) $count;
                        DB::table('mail_domains')->where('id', $domain->id)->update(['quarantine_count' => $count, 'queue_size' => $q['total'] ?? null]);
                    } catch (MailException $e) {
                        $out['errors']++;
                        DB::table('mail_domains')->where('id', $domain->id)->update(['provider_error' => Str::limit($e->getMessage(), 400, ''), 'updated_at' => now()]);
                        if ($e->kind === 'config') {
                            break; // the credentials are wrong: the rest would fail the same way
                        }
                    }
                }
                if ($q) {
                    DB::table('mail_queue_samples')->insert(['id' => strtolower((string) Str::ulid()), 'provider_account_id' => $account->id, 'queue_size' => $q['total'], 'deferred' => $q['deferred'], 'quarantined' => $quarantined, 'captured_at' => now()]);
                }
                $account->forceFill(['last_check_ok' => true, 'last_health_at' => now(), 'last_health_message' => 'Synchronised.'])->save();
            } catch (MailException $e) {
                $out['errors']++;
                $account->forceFill(['last_check_ok' => false, 'last_health_at' => now(), 'last_health_message' => Str::limit($e->getMessage(), 300, '')])->save();
            } catch (Throwable $e) {
                report($e);
                $out['errors']++;
            }
        }
        DB::table('mail_queue_samples')->where('captured_at', '<', now()->subDays(14))->delete();
        $this->recheckDns();

        return $out;
    }

    private function pullMigrations(object $domain, object $box, MailboxProviderAdapter $a): void
    {
        $migs = DB::table('mail_migrations')->where('mailbox_id', $box->id)->whereNotNull('provider_ref')->whereIn('status', ['idle', 'running', 'failed', 'queued'])->get();
        if ($migs->isEmpty() || ! ($a->capabilities()['migration'] ?? false)) {
            return;
        }
        $jobs = collect($a->readSyncJobs($box->local_part.'@'.$domain->domain))->keyBy('ref');
        foreach ($migs as $m) {
            $j = $jobs->get((string) $m->provider_ref);
            if (! $j) {
                DB::table('mail_migrations')->where('id', $m->id)->update(['status' => 'failed', 'last_message' => 'The job is no longer on the mail platform.', 'updated_at' => now()]);

                continue;
            }
            $status = ! $j['active'] ? 'stopped' : ($j['running'] ? 'running' : 'idle');
            DB::table('mail_migrations')->where('id', $m->id)->update(['status' => $status, 'last_run_at' => $j['last_run'] ? date('c', strtotime($j['last_run'])) : $m->last_run_at,
                'last_message' => $j['message'] ?? $m->last_message, 'updated_at' => now()]);
        }
    }

    /** Domains that are not fully set up are re-checked often (for 3 days); healthy ones daily. */
    public function recheckDns(): int
    {
        $n = 0;
        $every = (int) config('nelsis.email.dns_recheck_minutes', 30);
        $due = DB::table('mail_domains')->where(fn ($q) => $q
            ->where(fn ($w) => $w->where('ownership_status', '!=', 'verified')->where('created_at', '>', now()->subDays(3))->where(fn ($x) => $x->whereNull('dns_checked_at')->orWhere('dns_checked_at', '<', now()->subMinutes($every))))
            ->orWhere(fn ($w) => $w->where('ownership_status', 'verified')->where(fn ($x) => $x->whereNull('dns_checked_at')->orWhere('dns_checked_at', '<', now()->subDay()))))->limit(100)->get();
        foreach ($due as $d) {
            try {
                $this->lifecycle->checkDns($d);
                $n++;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $n;
    }
}
