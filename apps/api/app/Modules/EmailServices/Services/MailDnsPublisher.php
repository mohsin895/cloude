<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Domains\Services\DnsRules;
use App\Modules\Domains\Services\DomainOperations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Writes the mail records into a DNS zone that NELSIS hosts for the customer (Phase 11 zones), and only there. It never touches a
 * record it was not asked to manage, never silently replaces one a customer already has (MX, SPF, DMARC are reported as conflicts
 * and need an explicit "replace"), and keeps the old MX set so the change can be undone. DNS held elsewhere is left alone: the setup
 * page shows the exact records to add at that provider.
 */
final class MailDnsPublisher
{
    public function __construct(private readonly DomainOperations $domainOps) {}

    public static function zone(object $domain): ?object
    {
        return DB::table('dns_zones')->where('organization_id', $domain->organization_id)->where('name', strtolower($domain->domain))->where('status', '!=', 'disabled')->first();
    }

    /**
     * @param  list<array<string, mixed>>  $records  from MailDnsPlan::records
     * @param  array<string, mixed>  $settings
     * @return list<array{key: string, action: string, detail: string}>
     */
    public function publish(object $domain, array $records, array $settings, bool $replace, bool $includeMx): array
    {
        $zone = self::zone($domain) ?? throw ApiException::make('email.dns_not_hosted', 'The DNS for this domain is not hosted with us, so we cannot add the records for you. Add them at your DNS provider using the values shown.', 409);
        $report = [];
        DB::transaction(function () use ($zone, $domain, $records, $settings, $replace, $includeMx, &$report) {
            foreach ($records as $r) {
                if ($r['purpose'] === 'mx' && ! $includeMx) {
                    $report[] = ['key' => $r['key'], 'action' => 'skipped', 'detail' => 'MX is changed separately, when you are ready to move incoming mail.'];

                    continue;
                }
                $report[] = $this->one($zone, $domain, $r, $settings, $replace);
            }
            if ($includeMx && $domain->mx_mode === 'hosted') {
                $this->removeOtherMx($zone, $domain, $records, $replace, $report);
            }
        });
        $this->domainOps->queuePublish($zone->id);

        return $report;
    }

    /** Puts the MX set that existed before the cut-over back. */
    public function restoreMx(object $domain): int
    {
        $zone = self::zone($domain) ?? throw ApiException::make('email.dns_not_hosted', 'The DNS for this domain is not hosted with us.', 409);
        $prev = (array) json_decode((string) $domain->previous_mx, true);
        if ($prev === []) {
            throw ApiException::make('email.no_previous_mx', 'There is no earlier MX setting saved to go back to.', 409);
        }
        DB::transaction(function () use ($zone, $prev) {
            DB::table('dns_records')->where(['dns_zone_id' => $zone->id, 'type' => 'MX', 'name' => '@'])->delete();
            foreach ($prev as $m) {
                $this->insert($zone->id, 'MX', '@', (string) $m['content'], (int) ($m['ttl'] ?? 3600), (int) $m['priority']);
            }
        });
        $this->domainOps->queuePublish($zone->id);

        return count($prev);
    }

    /** @param array<string, mixed> $r @param array<string, mixed> $settings @return array{key: string, action: string, detail: string} */
    private function one(object $zone, object $domain, array $r, array $settings, bool $replace): array
    {
        $existing = DB::table('dns_records')->where(['dns_zone_id' => $zone->id, 'name' => $r['name']])->get();
        $same = $existing->first(fn ($e) => $e->type === $r['type'] && $this->normalise($e->content, $r['type']) === $this->normalise($r['content'], $r['type']) && (int) $e->priority === (int) $r['priority']);
        if ($same) {
            return ['key' => $r['key'], 'action' => 'unchanged', 'detail' => 'Already in your DNS.'];
        }
        DnsRules::checkContent($r['type'], $r['content'], fn (string $m) => throw ApiException::make('email.dns_invalid', $m, 422));

        switch ($r['purpose']) {
            case 'spf':
                $spf = $existing->first(fn ($e) => $e->type === 'TXT' && preg_match('/^v=spf1(\s|$)/i', trim($e->content)));
                if ($spf) {
                    $merged = MailDnsPlan::mergeSpf($spf->content, $settings);
                    if ($merged === trim($spf->content)) {
                        return ['key' => 'spf', 'action' => 'unchanged', 'detail' => 'Your SPF record already includes the mail platform.'];
                    }
                    if (! $replace) {
                        return ['key' => 'spf', 'action' => 'conflict', 'detail' => 'You already have an SPF record. Adding our part gives: '.$merged];
                    }
                    DB::table('dns_records')->where('id', $spf->id)->update(['content' => $merged, 'updated_at' => now()]);

                    return ['key' => 'spf', 'action' => 'updated', 'detail' => 'Added the mail platform to your existing SPF record.'];
                }
                break;
            case 'dmarc':
                $dm = $existing->first(fn ($e) => $e->type === 'TXT' && preg_match('/^v=DMARC1/i', trim($e->content)));
                if ($dm) {
                    if (! $replace) {
                        return ['key' => 'dmarc', 'action' => 'conflict', 'detail' => 'You already have a DMARC record; it was left as it is.'];
                    }
                    DB::table('dns_records')->where('id', $dm->id)->update(['content' => $r['content'], 'updated_at' => now()]);

                    return ['key' => 'dmarc', 'action' => 'updated', 'detail' => 'Replaced your DMARC record.'];
                }
                break;
            case 'dkim':
                $dk = $existing->first(fn ($e) => $e->type === 'TXT');
                if ($dk) {
                    DB::table('dns_records')->where('id', $dk->id)->update(['content' => $r['content'], 'updated_at' => now()]);

                    return ['key' => 'dkim', 'action' => 'updated', 'detail' => 'Updated the signing key.'];
                }
                break;
            case 'ownership':
                $old = $existing->first(fn ($e) => $e->type === 'TXT' && str_starts_with($e->content, 'nelsis-verify='));
                if ($old) {
                    DB::table('dns_records')->where('id', $old->id)->update(['content' => $r['content'], 'updated_at' => now()]);

                    return ['key' => 'ownership', 'action' => 'updated', 'detail' => 'Updated the verification record.'];
                }
                break;
            case 'autoconfig':
                if ($existing->isNotEmpty()) {
                    return ['key' => $r['key'], 'action' => 'skipped', 'detail' => 'The name '.$r['name'].' is already used; left as it is.'];
                }
                break;
            case 'mx':
                $others = $existing->filter(fn ($e) => $e->type === 'MX');
                if ($others->isNotEmpty() && ! $replace) {
                    return ['key' => $r['key'], 'action' => 'conflict', 'detail' => 'The domain already receives mail somewhere else. Moving it needs your confirmation.'];
                }
                break;
        }
        if ($r['type'] === 'CNAME' && $existing->isNotEmpty()) {
            return ['key' => $r['key'], 'action' => 'conflict', 'detail' => 'The name '.$r['name'].' already has other records, so a CNAME cannot be added.'];
        }
        if ($r['type'] !== 'CNAME' && $existing->contains(fn ($e) => $e->type === 'CNAME')) {
            return ['key' => $r['key'], 'action' => 'conflict', 'detail' => 'The name '.$r['name'].' already has a CNAME, which cannot share a name with other records.'];
        }
        $this->insert($zone->id, $r['type'], $r['name'], $r['content'], (int) $r['ttl'], $r['priority']);

        return ['key' => $r['key'], 'action' => 'created', 'detail' => 'Added.'];
    }

    /** On a confirmed cut-over the old MX set is saved and replaced. @param list<array<string, mixed>> $records @param list<array{key: string, action: string, detail: string}> $report */
    private function removeOtherMx(object $zone, object $domain, array $records, bool $replace, array &$report): void
    {
        $ours = array_map(fn ($r) => strtolower(rtrim($r['content'], '.')), array_filter($records, fn ($r) => $r['purpose'] === 'mx'));
        $others = DB::table('dns_records')->where(['dns_zone_id' => $zone->id, 'type' => 'MX', 'name' => '@'])->get()->filter(fn ($e) => ! in_array(strtolower(rtrim($e->content, '.')), $ours, true));
        if ($others->isEmpty() || ! $replace) {
            return;
        }
        DB::table('mail_domains')->where('id', $domain->id)->update(['previous_mx' => json_encode($others->map(fn ($e) => ['content' => $e->content, 'priority' => $e->priority, 'ttl' => $e->ttl])->values()), 'updated_at' => now()]);
        DB::table('dns_records')->whereIn('id', $others->pluck('id'))->delete();
        $report[] = ['key' => 'mx_old', 'action' => 'removed', 'detail' => 'Removed '.$others->count().' earlier MX record(s); they are saved so you can go back.'];
    }

    private function insert(string $zoneId, string $type, string $name, string $content, int $ttl, ?int $priority): void
    {
        DB::table('dns_records')->insert(['id' => strtolower((string) Str::ulid()), 'dns_zone_id' => $zoneId, 'type' => $type, 'name' => $name, 'content' => $content, 'ttl' => max(60, $ttl), 'priority' => $priority, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function normalise(string $c, string $type): string
    {
        return in_array($type, ['MX', 'CNAME'], true) ? strtolower(rtrim($c, '.')) : trim($c);
    }
}
