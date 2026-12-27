<?php

declare(strict_types=1);

namespace App\Modules\Portal\Services;

use App\Core\Exceptions\ApiException;
use App\Core\Support\Time\TimePresenter;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Read model for an organisation's services. Every query starts from `services.organization_id = ?`,
 * so a service of another organisation can never be listed or opened (it is simply "not found").
 */
final class ServiceReader
{
    public function __construct(private readonly TimePresenter $time) {}

    public function base(string $orgId): Builder
    {
        return DB::table('services as s')
            ->join('products as p', 'p.id', '=', 's.product_id')
            ->join('plans as pl', 'pl.id', '=', 's.plan_id')
            ->leftJoin('locations as l', 'l.id', '=', 's.location_id')
            ->leftJoin('servers as sv', 'sv.service_id', '=', 's.id')
            ->leftJoin('hosting_accounts as h', 'h.service_id', '=', 's.id')
            ->leftJoin('domains as d', 'd.service_id', '=', 's.id')
            ->leftJoin('subscriptions as sub', 'sub.service_id', '=', 's.id')
            ->where('s.organization_id', $orgId)
            ->select([
                's.id', 's.status', 's.label', 's.provider_ref', 's.created_at', 's.activated_at', 's.suspension_reason', 's.cancel_requested_at',
                'p.slug as product_slug', 'p.name as product_name', 'pl.slug as plan_slug', 'pl.name as plan_name', 'pl.specs as plan_specs',
                'l.code as location_code', 'l.city as location_city', 'l.country_code as location_country',
                'sv.hostname', 'sv.power_state', 'sv.vcpu', 'sv.ram_mb', 'sv.disk_gb',
                'h.primary_domain', 'd.fqdn',
                'sub.id as subscription_id', 'sub.next_due_at', 'sub.amount as sub_amount', 'sub.currency as sub_currency', 'sub.cycle as sub_cycle', 'sub.auto_renew', 'sub.cancel_at',
                DB::raw('(select sia.address from server_ip_addresses sia where sia.server_id = sv.id and sia.is_primary order by sia.version limit 1) as primary_ip'),
            ]);
    }

    /** @param array<string, mixed> $filters */
    public function filtered(string $orgId, array $filters): Builder
    {
        $q = $this->base($orgId);
        if (! empty($filters['type'])) {
            $q->whereIn('p.slug', ServiceTypes::slugs((string) $filters['type']) ?: ['__none__']);
        }
        if (! empty($filters['status'])) {
            $q->whereIn('s.status', (array) $filters['status']);
        } elseif (empty($filters['include_terminated'])) {
            $q->whereNotIn('s.status', ['terminated', 'cancelled']);
        }
        if (! empty($filters['location'])) {
            $q->where('l.code', $filters['location']);
        }
        if (! empty($filters['search'])) {
            $like = ListQuery::like((string) $filters['search']);
            $q->where(fn ($w) => $w->where('s.label', 'ilike', $like)->orWhere('s.provider_ref', 'ilike', $like)
                ->orWhere('pl.name', 'ilike', $like)->orWhere('p.name', 'ilike', $like)->orWhere('sv.hostname', 'ilike', $like)
                ->orWhere('h.primary_domain', 'ilike', $like)->orWhere('d.fqdn', 'ilike', $like)
                ->orWhereExists(fn ($e) => $e->from('server_ip_addresses as ip')->whereColumn('ip.server_id', 'sv.id')->whereRaw('host(ip.address) ilike ?', [$like])));
        }

        return $q;
    }

    public function findOrFail(string $orgId, string $id): object
    {
        $row = preg_match('/^[0-9a-z]{26}$/', $id) ? $this->base($orgId)->where('s.id', $id)->first() : null;

        return $row ?? throw ApiException::make('service.not_found', 'Service not found.', 404);
    }

    /** @return array<string, mixed> */
    public function present(object $r): array
    {
        $type = ServiceTypes::of($r->product_slug);

        return [
            'id' => $r->id,
            'name' => $r->label ?? $r->hostname ?? $r->fqdn ?? $r->primary_domain ?? $r->plan_name,
            'type' => $type,
            'status' => $r->status,
            'suspension_reason' => $r->suspension_reason,
            'product' => ['slug' => $r->product_slug, 'name' => $r->product_name],
            'plan' => ['slug' => $r->plan_slug, 'name' => $r->plan_name],
            'location' => $r->location_code ? ['code' => $r->location_code, 'city' => $r->location_city, 'country_code' => $r->location_country] : null,
            'hostname' => $r->hostname,
            'primary_ip' => $r->primary_ip,
            'domain' => $r->fqdn ?? $r->primary_domain,
            'power_state' => $r->power_state,
            'resources' => $r->vcpu ? ['vcpu' => (int) $r->vcpu, 'ram_mb' => (int) $r->ram_mb, 'disk_gb' => (int) $r->disk_gb] : null,
            'billing' => $r->subscription_id ? [
                'subscription_id' => $r->subscription_id, 'cycle' => $r->sub_cycle, 'currency' => $r->sub_currency,
                'amount_minor' => ListQuery::minor($r->sub_amount, $r->sub_currency), 'auto_renew' => (bool) $r->auto_renew,
                'next_due_at' => $this->iso($r->next_due_at), 'cancel_at' => $this->iso($r->cancel_at),
            ] : null,
            'cancel_requested_at' => $this->iso($r->cancel_requested_at),
            'activated_at' => $this->iso($r->activated_at),
            'created_at' => $this->iso($r->created_at),
        ];
    }

    public function iso(?string $ts): ?string
    {
        return $ts === null ? null : $this->time->iso(CarbonImmutable::parse($ts));
    }
}
