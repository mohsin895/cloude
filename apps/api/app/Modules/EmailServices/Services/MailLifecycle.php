<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Modules\Domains\Services\DomainRules;
use App\Modules\EmailServices\Mailbox\MailboxFactory;
use App\Modules\Providers\Models\ProviderAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Everything a customer (or staff acting for one) can do with a mail domain or mailbox. Rules live here, so the portal API, the staff
 * console and the order fulfilment all behave the same way. Each platform change is queued as a MailOperations row and shown to the
 * customer as "in progress" until the platform confirms it; local rows only change to their final state on that confirmation.
 */
final class MailLifecycle
{
    public const LOCAL_PART = '/^[a-z0-9](?:[a-z0-9._+-]{0,62}[a-z0-9])?$/';

    public function __construct(private readonly DnsResolver $dns, private readonly MailOperations $ops, private readonly MailDnsPublisher $publisher, private readonly AuditLogger $audit) {}

    public static function account(object $domain): ?ProviderAccount
    {
        return $domain->provider_account_id ? ProviderAccount::query()->with('provider')->find($domain->provider_account_id) : null;
    }

    /** @return array<string, mixed> the mail platform account's own settings (mail_host, mx_hosts, spf_include, ports…) */
    public static function settings(object $domain): array
    {
        return (array) self::account($domain)?->settings;
    }

    /** The platform a new business email service should use: active, tested, lowest priority number first. */
    public static function defaultAccount(): ?ProviderAccount
    {
        return ProviderAccount::query()->with('provider')->where('status', 'active')->where('last_check_ok', true)
            ->whereHas('provider', fn ($q) => $q->where('type', 'mailbox_hosting')->where('status', 'active'))->get()
            ->filter(fn (ProviderAccount $a) => MailboxFactory::supports((string) $a->provider?->adapter))
            ->sortBy(fn (ProviderAccount $a) => (int) (((array) $a->settings)['priority'] ?? 100))->first();
    }

    // ---------------------------------------------------------------- domains

    /** @param array{type:string, id:string}|null $actor */
    public function addDomain(object $service, string $name, ?array $actor = null, bool $fulfilling = false): object
    {
        $fqdn = strtolower(trim($name, " \t\n\r\0\x0B."));
        if (! DomainRules::hostname($fqdn) || substr_count($fqdn, '.') < 1 || strlen($fqdn) > 253 || preg_match('/[^a-z0-9.-]/', $fqdn)) {
            throw ApiException::make('validation.failed', 'Enter a domain name such as example.com (use the punycode form for international names).', 422, ['errors' => ['domain' => ['Enter a domain name such as example.com.']]]);
        }

        return DB::transaction(function () use ($service, $fqdn, $actor, $fulfilling) {
            $svc = DB::table('services')->where('id', $service->id)->lockForUpdate()->first() ?? throw ApiException::make('email.service_not_found', 'Service not found.', 404);
            if (! ($svc->status === 'active' || ($fulfilling && $svc->status === 'provisioning'))) {
                throw ApiException::make('email.service_inactive', 'This email service is not active yet.', 409);
            }
            MailEntitlements::assertCanAddDomain($svc->id);
            if (DB::table('mail_domains')->where('domain', $fqdn)->exists()) {
                throw ApiException::make('email.domain_taken', 'This domain is already set up for email. If it is yours, open a support ticket and we will help you move it.', 409);
            }
            $owned = DB::table('domains')->where(['fqdn' => $fqdn, 'organization_id' => $svc->organization_id])->whereIn('status', ['active', 'expiring'])->exists();
            $account = $svc->mail_account_id ? ProviderAccount::query()->with('provider')->find($svc->mail_account_id) : null;
            $id = strtolower((string) Str::ulid());
            DB::table('mail_domains')->insert([
                'id' => $id, 'service_id' => $svc->id, 'organization_id' => $svc->organization_id, 'domain' => $fqdn, 'provider_account_id' => $account?->id, 'verification_token' => bin2hex(random_bytes(16)),
                'ownership_status' => $owned ? 'verified' : 'pending', 'verified_at' => $owned ? now() : null, 'status' => $owned ? 'verified' : 'pending_verification',
                'dkim_selector' => 'nelsis', 'dmarc_report_address' => null, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $d = DB::table('mail_domains')->where('id', $id)->first();
            $this->audit->record('email.domain_added', null, null, ['domain' => $fqdn, 'auto_verified' => $owned], ['service' => $svc->id]);
            if ($owned) {
                $this->provisionOnPlatform($d, $actor); // registered with us, under this account: ownership is already proven
            } else {
                // a NELSIS-hosted zone lets us place the proof record ourselves
                $this->tryPlaceOwnershipRecord($d);
            }

            return DB::table('mail_domains')->where('id', $id)->first();
        });
    }

    /** @return array<string, mixed> the check result (the page shows it) */
    public function checkDns(object $domain, ?array $actor = null): array
    {
        $settings = self::settings($domain);
        $res = (new MailDnsVerifier($this->dns))->check($domain, $settings);
        $upd = ['spf_status' => $this->col($res['spf']['status']), 'dkim_status' => $this->col($res['dkim']['status']), 'dmarc_status' => $this->col($res['dmarc']['status']),
            'mx_status' => $res['mx']['status'], 'dns_checked_at' => now(), 'dns_observed' => json_encode(array_intersect_key($res, array_flip(['ownership', 'mx', 'spf', 'dkim', 'dmarc', 'autoconfig']))), 'updated_at' => now()];
        $newlyVerified = $domain->ownership_status !== 'verified' && $res['ownership']['status'] === 'ok';
        if ($newlyVerified) {
            $upd += ['ownership_status' => 'verified', 'verified_at' => now(), 'status' => 'verified'];
        }
        DB::table('mail_domains')->where('id', $domain->id)->update($upd);
        $fresh = DB::table('mail_domains')->where('id', $domain->id)->first();
        if ($newlyVerified) {
            $this->audit->record('email.domain_verified', null, null, ['domain' => $domain->domain]);
            $this->provisionOnPlatform($fresh, $actor);
            $fresh = DB::table('mail_domains')->where('id', $domain->id)->first();
        }

        return ['domain' => $fresh, 'checks' => array_intersect_key($res, array_flip(['ownership', 'mx', 'spf', 'dkim', 'dmarc', 'autoconfig'])), 'lookup_failed' => $res['failed'], 'newly_verified' => $newlyVerified];
    }

    /** The domain is proven ours: create it (and its signing key) on the mail platform. Idempotent. @param array{type:string, id:string}|null $actor */
    public function provisionOnPlatform(object $domain, ?array $actor = null): ?object
    {
        if ($domain->provider_state === 'active' || ! $domain->provider_account_id) {
            return null;
        }
        if (DB::table('mail_operations')->where(['mail_domain_id' => $domain->id, 'action' => 'domain_create'])->whereIn('status', ['queued', 'running', 'waiting'])->exists()) {
            return null;
        }
        DB::table('mail_domains')->where('id', $domain->id)->update(['provider_state' => 'pending', 'provider_error' => null, 'updated_at' => now()]);
        $attempt = DB::table('mail_operations')->where(['mail_domain_id' => $domain->id, 'action' => 'domain_create'])->count() + 1;

        return $this->ops->enqueue($domain, 'domain_create', [], null, "domain_create:{$domain->id}:{$attempt}", $actor);
    }

    /** @return list<array<string, mixed>> */
    public function dnsPlan(object $domain): array
    {
        $dkim = $domain->dkim_public_key ? ['selector' => (string) $domain->dkim_selector, 'public_key' => (string) $domain->dkim_public_key] : null;

        return MailDnsPlan::records($domain, self::settings($domain), $dkim);
    }

    /** @return list<array{key: string, action: string, detail: string}> */
    public function publishDns(object $domain, bool $replace, bool $includeMx): array
    {
        $report = $this->publisher->publish($domain, $this->dnsPlan($domain), self::settings($domain), $replace, $includeMx);
        $this->audit->record('email.dns_published', null, null, ['domain' => $domain->domain, 'replace' => $replace, 'mx' => $includeMx, 'result' => array_count_values(array_column($report, 'action'))]);

        return $report;
    }

    public function restoreMx(object $domain): int
    {
        $n = $this->publisher->restoreMx($domain);
        $this->audit->record('email.mx_restored', null, null, ['domain' => $domain->domain, 'records' => $n]);

        return $n;
    }

    public function setMxMode(object $domain, string $mode): void
    {
        DB::table('mail_domains')->where('id', $domain->id)->update(['mx_mode' => $mode, 'mx_status' => 'unknown', 'updated_at' => now()]);
        $this->audit->record('email.mx_mode_changed', null, null, ['domain' => $domain->domain, 'mode' => $mode]);
    }

    public function setDmarc(object $domain, string $policy, ?string $reportAddress): void
    {
        DB::table('mail_domains')->where('id', $domain->id)->update(['dmarc_policy' => $policy, 'dmarc_report_address' => $reportAddress, 'updated_at' => now()]);
        $this->audit->record('email.dmarc_settings_changed', null, null, ['domain' => $domain->domain, 'policy' => $policy]);
    }

    public function deleteDomain(object $domain, ?array $actor = null): ?object
    {
        if (DB::table('mailboxes')->where('mail_domain_id', $domain->id)->exists()) {
            throw ApiException::make('email.domain_not_empty', 'Delete this domain’s mailboxes first. Deleting a domain does not silently delete mail.', 409);
        }
        if ($domain->provider_state === 'none' || ! $domain->provider_account_id) {
            DB::table('mail_domains')->where('id', $domain->id)->delete();
            $this->audit->record('email.domain_removed', null, null, ['domain' => $domain->domain]);

            return null;
        }
        DB::table('mail_domains')->where('id', $domain->id)->update(['status' => 'deleting', 'updated_at' => now()]);
        $this->audit->record('email.domain_delete_requested', null, null, ['domain' => $domain->domain]);

        return $this->ops->enqueue(DB::table('mail_domains')->where('id', $domain->id)->first(), 'domain_delete', [], null, 'domain_delete:'.$domain->id.':'.(DB::table('mail_operations')->where(['mail_domain_id' => $domain->id, 'action' => 'domain_delete'])->count() + 1), $actor);
    }

    // ---------------------------------------------------------------- mailboxes

    /** @param array{type:string, id:string}|null $actor @return array{0: object, 1: object} mailbox, operation */
    public function createMailbox(object $domain, string $localPart, ?string $name, string $password, ?int $quotaMb, bool $forceChange, ?array $actor = null): array
    {
        $this->assertUsable($domain);
        $local = strtolower(trim($localPart));
        if (! preg_match(self::LOCAL_PART, $local) || str_contains($local, '..')) {
            throw ApiException::make('validation.failed', 'Use letters, digits and . _ + - in the mailbox name.', 422, ['errors' => ['local_part' => ['Use letters, digits and . _ + - in the mailbox name.']]]);
        }
        PasswordPolicy::assertValid($password, $local);

        return DB::transaction(function () use ($domain, $local, $name, $password, $quotaMb, $forceChange, $actor) {
            DB::table('services')->where('id', $domain->service_id)->lockForUpdate()->first();
            $pkg = MailEntitlements::package($domain->service_id) ?? throw ApiException::make('email.no_package', 'This service has no email package attached yet.', 409);
            $quota = $quotaMb ?? (int) $pkg->storage_per_mailbox_mb;
            if ($quota < 100) {
                throw ApiException::make('validation.failed', 'A mailbox needs at least 100 MB.', 422, ['errors' => ['quota_mb' => ['A mailbox needs at least 100 MB.']]]);
            }
            MailEntitlements::assertCanAddMailbox($domain->service_id, $quota);
            if (DB::table('mailboxes')->where(['mail_domain_id' => $domain->id, 'local_part' => $local])->exists() || DB::table('mail_aliases')->where(['mail_domain_id' => $domain->id, 'source' => $local.'@'.$domain->domain])->exists()) {
                throw ApiException::make('email.address_taken', "{$local}@{$domain->domain} already exists.", 409);
            }
            $id = strtolower((string) Str::ulid());
            DB::table('mailboxes')->insert(['id' => $id, 'mail_domain_id' => $domain->id, 'local_part' => $local, 'quota_mb' => $quota, 'status' => 'provisioning', 'display_name' => $name ? Str::limit(trim($name), 120, '') : null,
                'force_password_change' => $forceChange, 'created_at' => now(), 'updated_at' => now()]);
            $box = DB::table('mailboxes')->where('id', $id)->first();
            $op = $this->ops->enqueue($domain, 'mailbox_create', ['password_enc' => MailOperations::seal($password), 'force_change' => $forceChange], $box, "mailbox_create:{$id}", $actor);
            $this->audit->record('email.mailbox_requested', null, null, ['address' => $local.'@'.$domain->domain, 'quota_mb' => $quota]);

            return [$box, $op];
        });
    }

    public function suspend(object $domain, object $box, bool $suspend, ?array $actor = null): object
    {
        if ($suspend && $box->status !== 'active' || ! $suspend && $box->status !== 'suspended') {
            throw ApiException::make('email.mailbox_state', $suspend ? 'Only an active mailbox can be suspended.' : 'Only a suspended mailbox can be reactivated.', 409);
        }
        $this->noPending($box, ['mailbox_suspend', 'mailbox_unsuspend', 'mailbox_delete']);
        $this->audit->record($suspend ? 'email.mailbox_suspend_requested' : 'email.mailbox_unsuspend_requested', null, null, ['address' => $box->local_part.'@'.$domain->domain]);

        return $this->ops->enqueue($domain, $suspend ? 'mailbox_suspend' : 'mailbox_unsuspend', [], $box, null, $actor);
    }

    public function changePassword(object $domain, object $box, string $password, bool $forceChange, ?array $actor = null): object
    {
        if (! in_array($box->status, ['active', 'suspended'], true)) {
            throw ApiException::make('email.mailbox_state', 'The password can be changed once the mailbox is ready.', 409);
        }
        PasswordPolicy::assertValid($password, $box->local_part);
        $this->noPending($box, ['mailbox_password', 'mailbox_delete']);
        $this->audit->record('email.password_change_requested', null, null, ['address' => $box->local_part.'@'.$domain->domain, 'forced' => $forceChange]);

        return $this->ops->enqueue($domain, 'mailbox_password', ['password_enc' => MailOperations::seal($password), 'force_change' => $forceChange], $box, null, $actor);
    }

    public function changeQuota(object $domain, object $box, int $quotaMb, ?array $actor = null): object
    {
        if (! in_array($box->status, ['active', 'suspended'], true)) {
            throw ApiException::make('email.mailbox_state', 'Storage can be changed once the mailbox is ready.', 409);
        }
        if ($quotaMb < 100) {
            throw ApiException::make('validation.failed', 'A mailbox needs at least 100 MB.', 422, ['errors' => ['quota_mb' => ['A mailbox needs at least 100 MB.']]]);
        }
        $usedMb = $box->used_bytes === null ? 0 : (int) ceil(((int) $box->used_bytes) / 1048576);
        if ($quotaMb < $usedMb) {
            throw ApiException::make('email.quota_below_usage', "This mailbox already uses {$usedMb} MB. Free some space first.", 422);
        }

        return DB::transaction(function () use ($domain, $box, $quotaMb, $actor) {
            DB::table('services')->where('id', $domain->service_id)->lockForUpdate()->first();
            MailEntitlements::assertCanSetQuota($domain->service_id, $quotaMb, (int) $box->quota_mb);
            $this->noPending($box, ['mailbox_quota', 'mailbox_delete']);
            $this->audit->record('email.quota_change_requested', null, null, ['address' => $box->local_part.'@'.$domain->domain, 'from_mb' => (int) $box->quota_mb, 'to_mb' => $quotaMb]);

            return $this->ops->enqueue($domain, 'mailbox_quota', ['quota_mb' => $quotaMb], $box, null, $actor);
        });
    }

    public function deleteMailbox(object $domain, object $box, ?array $actor = null): object
    {
        if ($box->status === 'deleting') {
            throw ApiException::make('email.mailbox_state', 'This mailbox is already being deleted.', 409);
        }
        DB::table('mailboxes')->where('id', $box->id)->update(['status' => 'deleting', 'updated_at' => now()]);
        $this->audit->record('email.mailbox_delete_requested', null, null, ['address' => $box->local_part.'@'.$domain->domain]);
        $key = 'mailbox_delete:'.$box->id.':'.(DB::table('mail_operations')->where(['mailbox_id' => $box->id, 'action' => 'mailbox_delete'])->count() + 1);

        return $this->ops->enqueue($domain, 'mailbox_delete', [], $box, $key, $actor);
    }

    /** @param list<string> $allow @param list<string> $block */
    public function updateSpam(object $domain, string $level, bool $phishing, array $allow, array $block, ?array $actor = null): object
    {
        if ($domain->provider_state !== 'active') {
            throw ApiException::make('email.domain_not_ready', 'Spam settings can be applied once the domain is active on the mail platform.', 409);
        }
        foreach ([$allow, $block] as $list) {
            foreach ($list as $e) {
                if (! (filter_var($e, FILTER_VALIDATE_EMAIL) || DomainRules::hostname($e))) {
                    throw ApiException::make('validation.failed', "“{$e}” is not an email address or a domain.", 422, ['errors' => ['senders' => ["“{$e}” is not an email address or a domain."]]]);
                }
            }
        }
        if (array_intersect(array_map('strtolower', $allow), array_map('strtolower', $block)) !== []) {
            throw ApiException::make('validation.failed', 'A sender cannot be on both the allow and the block list.', 422, ['errors' => ['senders' => ['A sender cannot be on both the allow and the block list.']]]);
        }
        $this->noPendingDomain($domain, ['spam_apply']);
        $this->audit->record('email.spam_settings_requested', null, null, ['domain' => $domain->domain, 'level' => $level, 'phishing' => $phishing]);

        return $this->ops->enqueue($domain, 'spam_apply', ['domain_settings' => ['spam_level' => $level, 'phishing_protection' => $phishing,
            'allow_senders' => array_values(array_unique(array_map('strtolower', $allow))), 'block_senders' => array_values(array_unique(array_map('strtolower', $block)))]], null, null, $actor);
    }

    // ---------------------------------------------------------------- migration

    /** @param array{host: string, port: int, user: string, password: string, encryption: string, interval_minutes: int, delete_from_source: bool} $src @return array{0: object, 1: object} */
    public function startMigration(object $domain, object $box, array $src, ?array $actor = null): array
    {
        $this->assertUsable($domain);
        if ($box->status !== 'active') {
            throw ApiException::make('email.mailbox_state', 'Mail can be migrated into an active mailbox.', 409);
        }
        if (! in_array($src['port'], (array) config('nelsis.email.migration_ports'), true)) {
            throw ApiException::make('validation.failed', 'Use the IMAP port 993 (SSL) or 143 (STARTTLS). Unencrypted connections are not supported.', 422, ['errors' => ['port' => ['Use 993 or 143.']]]);
        }
        MailHostGuard::assertPublic($src['host']);
        if (DB::table('mail_migrations')->where('mailbox_id', $box->id)->whereNotIn('status', ['failed', 'stopped', 'removed'])->exists()) {
            throw ApiException::make('email.migration_exists', 'This mailbox already has a migration running. Remove it first.', 409);
        }
        $id = strtolower((string) Str::ulid());
        DB::table('mail_migrations')->insert(['id' => $id, 'mailbox_id' => $box->id, 'organization_id' => $domain->organization_id, 'source_host' => strtolower($src['host']), 'source_port' => $src['port'],
            'source_user' => $src['user'], 'encryption' => $src['encryption'], 'interval_minutes' => $src['interval_minutes'], 'delete_from_source' => $src['delete_from_source'], 'status' => 'queued',
            'created_by_type' => $actor['type'] ?? null, 'created_by_id' => $actor['id'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
        $op = $this->ops->enqueue($domain, 'migration_create', ['migration_id' => $id, 'source_password_enc' => MailOperations::seal($src['password'])], $box, "migration_create:{$id}", $actor);
        $this->audit->record('email.migration_requested', null, null, ['address' => $box->local_part.'@'.$domain->domain, 'source_host' => strtolower($src['host'])]);

        return [DB::table('mail_migrations')->where('id', $id)->first(), $op];
    }

    public function removeMigration(object $domain, object $box, object $mig, ?array $actor = null): ?object
    {
        if (! $mig->provider_ref) {
            DB::table('mail_migrations')->where('id', $mig->id)->delete();

            return null;
        }
        DB::table('mail_migrations')->where('id', $mig->id)->update(['status' => 'removing', 'updated_at' => now()]);

        return $this->ops->enqueue($domain, 'migration_delete', ['migration_id' => $mig->id], $box, 'migration_delete:'.$mig->id.':'.(DB::table('mail_operations')->where(['mailbox_id' => $box->id, 'action' => 'migration_delete'])->count() + 1), $actor);
    }

    // ---------------------------------------------------------------- helpers

    private function assertUsable(object $domain): void
    {
        if ($domain->ownership_status !== 'verified') {
            throw ApiException::make('email.domain_unverified', 'Verify that you own this domain first.', 409);
        }
        if ($domain->provider_state !== 'active') {
            throw ApiException::make('email.domain_not_ready', $domain->provider_state === 'error' ? 'This domain could not be set up on the mail platform. Our team has been notified.' : 'This domain is still being set up on the mail platform. Try again in a minute.', 409);
        }
        if (in_array($domain->status, ['deleting', 'suspended'], true)) {
            throw ApiException::make('email.domain_state', 'This domain cannot be changed right now.', 409);
        }
    }

    /** @param list<string> $actions */
    private function noPending(object $box, array $actions): void
    {
        if (DB::table('mail_operations')->where('mailbox_id', $box->id)->whereIn('action', $actions)->whereIn('status', ['queued', 'running', 'waiting'])->exists()) {
            throw ApiException::make('email.change_pending', 'A change to this mailbox is already being applied. Wait for it to finish.', 409);
        }
    }

    /** @param list<string> $actions */
    private function noPendingDomain(object $domain, array $actions): void
    {
        if (DB::table('mail_operations')->where('mail_domain_id', $domain->id)->whereIn('action', $actions)->whereIn('status', ['queued', 'running', 'waiting'])->exists()) {
            throw ApiException::make('email.change_pending', 'This change is already being applied. Wait for it to finish.', 409);
        }
    }

    private function col(string $status): string
    {
        return in_array($status, ['ok', 'missing', 'invalid', 'unknown'], true) ? $status : 'unknown';
    }

    private function tryPlaceOwnershipRecord(object $domain): void
    {
        // Only into a zone the same organisation already hosts with us: the customer controls it, so the record proves nothing new,
        // but it saves them a step. It does not mark the domain verified; the DNS check does that.
        $zone = MailDnsPublisher::zone($domain);
        if ($zone) {
            try {
                $plan = array_values(array_filter($this->dnsPlan($domain), fn ($r) => $r['purpose'] === 'ownership'));
                $this->publisher->publish($domain, $plan, self::settings($domain), false, false);
            } catch (ApiException) {
                // the customer can place it by hand from the setup page
            }
        }
    }
}
