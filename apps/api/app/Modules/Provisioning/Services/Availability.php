<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Services;

use Illuminate\Support\Facades\DB;

/**
 * Where a plan can be ordered, and whether there is room for it.
 *
 * Location status comes from staff (plan_locations) and the data-centre status (locations.status).
 * Capacity comes only from capacity pools that staff (or, later, a provider sync) record: free units =
 * total − reserved − units held by live services of plans that consume the same resource there.
 *
 * Nothing is assumed. A plan that declares resource needs but has no pool at a location is reported as
 * "unverified" (capacity is confirmed by our team before provisioning); a plan with no declared needs
 * is "not_tracked". Only a pool that is too small makes a plan sold out.
 */
final class Availability
{
    /** Service states that hold capacity. */
    public const HOLDING = ['pending', 'provisioning', 'active', 'suspended'];

    /** Free instances at or below this count show as "limited". */
    public const LIMITED_AT = 3;

    /**
     * @param  list<string>  $planIds
     * @return array<string, list<array{code:string, city:string, country_code:string, location_id:string, status:string, capacity:string, free_instances:int|null}>>
     */
    public function forPlans(array $planIds, bool $includeHidden = false): array
    {
        if ($planIds === []) {
            return [];
        }
        $rows = DB::table('plan_locations as pl')->join('locations as l', 'l.id', '=', 'pl.location_id')
            ->whereIn('pl.plan_id', $planIds)->when(! $includeHidden, fn ($q) => $q->where('pl.status', '!=', 'hidden'))
            ->whereIn('l.status', ['live', 'coming_soon'])
            ->orderBy('pl.sort')->orderBy('l.sort')
            ->get(['pl.plan_id', 'pl.status', 'l.id as location_id', 'l.code', 'l.city', 'l.country_code', 'l.status as location_status']);
        $requirements = DB::table('plan_resource_requirements')->whereIn('plan_id', $planIds)->get()->groupBy('plan_id');

        $out = [];
        foreach ($rows as $r) {
            $cap = $this->capacity($requirements->get($r->plan_id, collect())->all(), $r->location_id, 1);
            $status = match (true) {
                $r->location_status !== 'live' => 'coming_soon',
                $r->status === 'sold_out', $cap['state'] === 'insufficient' => 'sold_out',
                $r->status === 'limited', $cap['free_instances'] !== null && $cap['free_instances'] <= self::LIMITED_AT => 'limited',
                default => 'available',
            };
            $out[$r->plan_id][] = [
                'code' => $r->code, 'city' => $r->city, 'country_code' => $r->country_code, 'location_id' => $r->location_id,
                'status' => $status, 'capacity' => $cap['state'], 'free_instances' => $cap['free_instances'],
            ];
        }

        return $out;
    }

    /**
     * Capacity for $quantity instances of a plan at a location.
     *
     * @param  list<object{resource:string, units:int}>  $requirements
     * @return array{state:'not_tracked'|'unverified'|'ok'|'insufficient', free_instances:int|null, short: list<string>}
     */
    public function capacity(array $requirements, string $locationId, int $quantity): array
    {
        if ($requirements === []) {
            return ['state' => 'not_tracked', 'free_instances' => null, 'short' => []];
        }
        $pools = DB::table('capacity_pools')->where('location_id', $locationId)->whereIn('resource', array_map(fn ($r) => $r->resource, $requirements))->get()->keyBy('resource');
        $free = null;
        $short = [];
        $unverified = false;
        foreach ($requirements as $req) {
            $pool = $pools->get($req->resource);
            if (! $pool) {
                $unverified = true;

                continue;
            }
            $used = $this->used($req->resource, $locationId);
            $available = max(0, (int) $pool->total_units - (int) $pool->reserved_units - $used);
            $instances = intdiv($available, max(1, (int) $req->units));
            $free = $free === null ? $instances : min($free, $instances);
            if ($available < (int) $req->units * $quantity) {
                $short[] = $req->resource;
            }
        }

        return [
            'state' => $short !== [] ? 'insufficient' : ($unverified ? 'unverified' : 'ok'),
            'free_instances' => $unverified ? null : $free,
            'short' => $short,
        ];
    }

    /** Pool usage for the admin capacity screen. @return array{used:int, free:int} */
    public function poolUsage(object $pool): array
    {
        $used = $this->used((string) $pool->resource, (string) $pool->location_id);

        return ['used' => $used, 'free' => max(0, (int) $pool->total_units - (int) $pool->reserved_units - $used)];
    }

    /**
     * Units held at a location: live services, plus order items that are ordered but not yet turned into
     * services (unpaid orders inside their payment window, and paid orders waiting for fulfilment).
     */
    private function used(string $resource, string $locationId): int
    {
        $services = (int) DB::table('services as s')
            ->join('plan_resource_requirements as r', fn ($j) => $j->on('r.plan_id', '=', 's.plan_id')->where('r.resource', '=', $resource))
            ->where('s.location_id', $locationId)->whereIn('s.status', self::HOLDING)->sum('r.units');
        $ordered = (int) DB::table('order_items as i')->join('orders as o', 'o.id', '=', 'i.order_id')
            ->join('plan_resource_requirements as r', fn ($j) => $j->on('r.plan_id', '=', 'i.plan_id')->where('r.resource', '=', $resource))
            ->where('i.location_id', $locationId)->where('i.status', 'pending')->whereIn('o.status', ['pending', 'awaiting_payment', 'paid', 'processing'])
            ->sum(DB::raw('r.units * i.quantity'));

        return $services + $ordered;
    }
}
