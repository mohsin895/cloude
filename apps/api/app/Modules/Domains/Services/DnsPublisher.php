<?php

declare(strict_types=1);

namespace App\Modules\Domains\Services;

use App\Modules\Domains\Registrar\RegistrarAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Makes the registrar's DNS zone match the zone stored here.
 *
 * The first publish of a zone is additive in both directions (records already at the registrar are imported, local ones are
 * pushed) so a transferred-in domain never loses its existing records. Later publishes make the registrar match NELSIS.
 * Registrar-owned system records (SOA, apex NS) are never touched. A zone is "active" only when its domain's delegation
 * points at the registrar's name servers; otherwise records are saved but not served, and the zone stays "pending".
 */
final class DnsPublisher
{
    /** @return array<string, mixed> */
    public function publish(string $zoneId, RegistrarAdapter $a): array
    {
        $zone = DB::table('dns_zones')->where('id', $zoneId)->first() ?? throw new \RuntimeException('The DNS zone no longer exists.');
        $first = ! DB::table('domain_operations')->where('action', 'dns_publish')->where('status', 'succeeded')->where('params->zone_id', $zoneId)->exists();
        $remote = $a->listRecords($zone->name);
        $system = array_values(array_filter($remote, fn ($r) => $r['system']));
        $remote = array_values(array_filter($remote, fn ($r) => ! $r['system'] && ! ($r['type'] === 'NS' && $r['name'] === '@') && in_array($r['type'], DnsRules::TYPES, true)));
        $local = DB::table('dns_records')->where('dns_zone_id', $zoneId)->get()->map(fn ($r) => ['id' => $r->id, 'type' => $r->type, 'name' => $r->name, 'content' => $r->content, 'ttl' => (int) $r->ttl, 'priority' => $r->priority !== null ? (int) $r->priority : null])
            ->filter(fn ($r) => ! ($r['type'] === 'NS' && $r['name'] === '@'))->values()->all();

        $remoteByKey = [];
        foreach ($remote as $r) {
            $remoteByKey[DnsRules::key($r)] = $r;
        }
        $localByKey = [];
        foreach ($local as $r) {
            $localByKey[DnsRules::key($r)] = $r;
        }
        $n = ['created' => 0, 'updated' => 0, 'deleted' => 0, 'imported' => 0, 'skipped' => 0];
        foreach ($localByKey as $k => $r) {
            if (! isset($remoteByKey[$k])) {
                $a->createRecord($zone->name, $r);
                $n['created']++;
            } elseif ($remoteByKey[$k]['ttl'] !== $r['ttl']) {
                $a->updateRecord($zone->name, $remoteByKey[$k]['ref'], $r);
                $n['updated']++;
            }
        }
        foreach ($remoteByKey as $k => $r) {
            if (isset($localByKey[$k])) {
                continue;
            }
            if ($first) {
                $v = DnsRules::importable($r);
                if ($v === null) {
                    $n['skipped']++;

                    continue;
                }
                DB::table('dns_records')->insert($v + ['id' => strtolower((string) Str::ulid()), 'dns_zone_id' => $zoneId, 'created_at' => now(), 'updated_at' => now()]);
                $n['imported']++;
            } else {
                $a->deleteRecord($zone->name, $r['ref']);
                $n['deleted']++;
            }
        }

        $apex = array_map(fn ($r) => strtolower(rtrim($r['content'], '.')), array_filter($system, fn ($r) => $r['type'] === 'NS' && $r['name'] === '@'));
        $delegation = $a->nameservers($zone->name);
        $served = $apex !== [] && $delegation !== [] && array_diff($delegation, $apex) === [];
        DB::table('dns_zones')->where('id', $zoneId)->update(['status' => $served ? 'active' : 'pending', 'updated_at' => now()]);
        if ($apex !== [] && ! DB::table('dns_records')->where(['dns_zone_id' => $zoneId, 'type' => 'NS', 'name' => '@'])->exists()) {
            foreach ($apex as $ns) {
                DB::table('dns_records')->insert(['id' => strtolower((string) Str::ulid()), 'dns_zone_id' => $zoneId, 'type' => 'NS', 'name' => '@', 'content' => $ns, 'ttl' => 3600, 'priority' => null, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        return $n + ['served' => $served, 'first' => $first];
    }
}
