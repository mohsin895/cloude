<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Services;

use App\Core\Exceptions\ApiException;
use Illuminate\Support\Facades\DB;

/**
 * What a business email service may use: the package it was sold as (email_packages, mapped to a catalogue plan) against what it
 * already has. Storage is a pool: the quotas of all mailboxes of the service together may not exceed it, so "storage allocation" is
 * a real limit and not a label. A mailbox being deleted still counts until the platform confirms it is gone.
 */
final class MailEntitlements
{
    public static function package(string $serviceId): ?object
    {
        return DB::table('email_packages as p')->join('services as s', 's.plan_id', '=', 'p.plan_id')->where('s.id', $serviceId)->where('p.active', true)->first(['p.*']);
    }

    /** @return array{domains: int, mailboxes: int, allocated_mb: int, used_bytes: int} */
    public static function usage(string $serviceId): array
    {
        $d = DB::table('mail_domains')->where('service_id', $serviceId)->whereNotIn('status', ['deleting'])->pluck('id');
        $m = DB::table('mailboxes')->whereIn('mail_domain_id', $d)->selectRaw('count(*) as n, coalesce(sum(quota_mb),0) as q, coalesce(sum(used_bytes),0) as u')->first();

        return ['domains' => $d->count(), 'mailboxes' => (int) $m->n, 'allocated_mb' => (int) $m->q, 'used_bytes' => (int) $m->u];
    }

    /** @return array<string, mixed> */
    public static function summary(string $serviceId): array
    {
        $p = self::package($serviceId);
        $u = self::usage($serviceId);

        return ['package' => $p ? ['name' => $p->name, 'mailboxes' => (int) $p->mailboxes_included, 'domains' => (int) $p->domains_included, 'storage_pool_mb' => (int) $p->storage_pool_mb,
            'default_quota_mb' => (int) $p->storage_per_mailbox_mb, 'max_quota_mb' => (int) $p->max_mailbox_quota_mb, 'send_limit_per_hour' => (int) $p->send_limit_per_hour,
            'features' => (array) json_decode((string) $p->features, true)] : null, 'usage' => $u];
    }

    public static function assertCanAddDomain(string $serviceId): void
    {
        $p = self::package($serviceId) ?? throw ApiException::make('email.no_package', 'This service has no email package attached yet. Our team will set it up; open a support ticket if it takes long.', 409);
        if (self::usage($serviceId)['domains'] >= (int) $p->domains_included) {
            throw ApiException::make('email.domain_limit', "Your package includes {$p->domains_included} ".($p->domains_included === 1 ? 'domain' : 'domains').'. Upgrade to add another.', 409);
        }
    }

    public static function assertCanAddMailbox(string $serviceId, int $quotaMb): void
    {
        $p = self::package($serviceId) ?? throw ApiException::make('email.no_package', 'This service has no email package attached yet.', 409);
        $u = self::usage($serviceId);
        if ($u['mailboxes'] >= (int) $p->mailboxes_included) {
            throw ApiException::make('email.mailbox_limit', "Your package includes {$p->mailboxes_included} ".($p->mailboxes_included === 1 ? 'mailbox' : 'mailboxes').'. Delete one or upgrade.', 409);
        }
        self::assertQuota($p, $u, $quotaMb, 0);
    }

    public static function assertCanSetQuota(string $serviceId, int $quotaMb, int $currentMb): void
    {
        $p = self::package($serviceId) ?? throw ApiException::make('email.no_package', 'This service has no email package attached yet.', 409);
        self::assertQuota($p, self::usage($serviceId), $quotaMb, $currentMb);
    }

    /** @param array{allocated_mb: int} $u */
    private static function assertQuota(object $p, array $u, int $quotaMb, int $currentMb): void
    {
        if ($quotaMb > (int) $p->max_mailbox_quota_mb) {
            throw ApiException::make('email.quota_too_large', 'A single mailbox can hold at most '.self::fmt((int) $p->max_mailbox_quota_mb).' on this package.', 422);
        }
        $left = (int) $p->storage_pool_mb - ($u['allocated_mb'] - $currentMb);
        if ($quotaMb > $left) {
            throw ApiException::make('email.pool_exhausted', 'Your package has '.self::fmt(max($left, 0)).' of storage left to allocate; this needs '.self::fmt($quotaMb).'. Lower other mailboxes or upgrade.', 409);
        }
    }

    private static function fmt(int $mb): string
    {
        return $mb >= 1024 ? rtrim(rtrim(number_format($mb / 1024, 1), '0'), '.').' GB' : $mb.' MB';
    }
}
