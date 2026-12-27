<?php

declare(strict_types=1);

namespace App\Modules\Portal\Http\Controllers;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Companies\Services\OrganizationContext;
use App\Modules\Domains\Models\DnsRecord;
use App\Modules\Domains\Models\DnsZone;
use App\Modules\Domains\Services\DnsRules;
use App\Modules\Domains\Services\DomainOperations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * DNS management. Records are validated and stored per zone. A zone's status shows whether NELSIS name
 * servers are publishing it: "pending" means records are saved but not yet served (no DNS provider is
 * connected), and the panel says so.
 */
final class DnsController
{
    public const TYPES = DnsRules::TYPES;

    public function __construct(private readonly AuditLogger $audit, private readonly DomainOperations $ops) {}

    public function zones(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.view');

        return ApiResponse::ok(DB::table('dns_zones as z')->where('z.organization_id', $ctx->organization->id)
            ->leftJoin('dns_records as r', 'r.dns_zone_id', '=', 'z.id')
            ->groupBy('z.id', 'z.name', 'z.status', 'z.domain_id')->orderBy('z.name')
            ->get(['z.id', 'z.name', 'z.status', 'z.domain_id', DB::raw('count(r.id) as record_count')])
            ->map(fn ($z) => ['id' => $z->id, 'name' => $z->name, 'status' => $z->status, 'domain_id' => $z->domain_id, 'record_count' => (int) $z->record_count]));
    }

    public function records(Request $request, string $organization, string $zone): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.view');
        $z = $this->zone($ctx, $zone);
        $f = $request->validate(['type' => ['sometimes', 'nullable', Rule::in(self::TYPES)], 'search' => ['sometimes', 'nullable', 'string', 'max:100']]);

        $records = $z->records()
            ->when($f['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->when($f['search'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('name', 'ilike', '%'.addcslashes($s, '%_').'%')->orWhere('content', 'ilike', '%'.addcslashes($s, '%_').'%')))
            ->orderByRaw("case type when 'NS' then 0 when 'A' then 1 when 'AAAA' then 2 when 'CNAME' then 3 when 'MX' then 4 else 5 end")->orderBy('name')->get()
            ->map(fn (DnsRecord $r) => ['id' => $r->id, 'type' => $r->type, 'name' => $r->name, 'content' => $r->content, 'ttl' => $r->ttl, 'priority' => $r->priority]);

        $last = DB::table('domain_operations')->where('action', 'dns_publish')->where('params->zone_id', $z->id)->orderByDesc('created_at')->first(['status', 'error', 'finished_at']);

        return ApiResponse::ok(['zone' => ['id' => $z->id, 'name' => $z->name, 'status' => $z->status, 'managed' => (bool) $z->provider_account_id,
            'publish' => $last ? ['status' => $last->status, 'message' => in_array($last->status, ['failed', 'needs_review'], true) ? $last->error : null, 'at' => $last->finished_at] : null],
            'records' => $records, 'can_manage' => $ctx->can('domains.manage')]);
    }

    public function store(Request $request, string $organization, string $zone): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('domains.manage');
        $z = $this->zone($ctx, $zone);
        $data = $this->validated($request, $z);
        $record = $z->records()->create($data);
        $this->audit->record('dns_record.created', $record, null, $data, ['zone' => $z->name]);
        $this->ops->queuePublish($z->id);

        return ApiResponse::created(['id' => $record->id] + $data);
    }

    public function update(Request $request, string $organization, string $zone, string $record): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('domains.manage');
        $z = $this->zone($ctx, $zone);
        $r = $z->records()->whereKey($record)->first() ?? throw ApiException::make('dns.record_not_found', 'Record not found.', 404);
        $data = $this->validated($request, $z, $r);
        $old = $r->only(array_keys($data));
        $r->update($data);
        $this->audit->record('dns_record.updated', $r, $old, $data, ['zone' => $z->name]);
        $this->ops->queuePublish($z->id);

        return ApiResponse::ok(['id' => $r->id] + $data);
    }

    public function destroy(Request $request, string $organization, string $zone, string $record): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('domains.manage');
        $z = $this->zone($ctx, $zone);
        $r = $z->records()->whereKey($record)->first() ?? throw ApiException::make('dns.record_not_found', 'Record not found.', 404);
        if ($z->provider_account_id && $r->type === 'NS' && $r->name === '@') {
            throw ApiException::make('dns.ns_managed', 'The zone’s own name servers are changed under the domain’s name server settings, not here.', 422);
        }
        if ($r->type === 'NS' && $r->name === '@' && $z->records()->where(['type' => 'NS', 'name' => '@'])->count() <= 2) {
            throw ApiException::make('dns.ns_minimum', 'A zone needs at least two name server records at the apex.', 422);
        }
        $this->audit->record('dns_record.deleted', $r, $r->only(['type', 'name', 'content', 'ttl', 'priority']), null, ['zone' => $z->name]);
        $r->delete();
        $this->ops->queuePublish($z->id);

        return ApiResponse::noContent();
    }

    private function zone(OrganizationContext $ctx, string $id): DnsZone
    {
        return DnsZone::query()->where('organization_id', $ctx->organization->id)->whereKey($id)->first()
            ?? throw ApiException::make('dns.zone_not_found', 'DNS zone not found.', 404);
    }

    /** @return array{type:string, name:string, content:string, ttl:int, priority:int|null} */
    private function validated(Request $request, DnsZone $zone, ?DnsRecord $existing = null): array
    {
        if ($existing) { // PATCH: unspecified fields keep their current values
            $request->mergeIfMissing(['type' => $existing->type, 'name' => $existing->name, 'content' => $existing->content, 'ttl' => $existing->ttl, 'priority' => $existing->priority]);
        }
        $d = $request->validate(DnsRules::rules((string) $request->input('type')));
        $type = $d['type'];
        $name = strtolower($d['name']);
        $content = trim($d['content']);
        $fail = fn (string $msg) => DnsRules::fail($msg);
        DnsRules::checkContent($type, $content, $fail);
        if ($zone->provider_account_id && $type === 'NS' && $name === '@') {
            $fail('The zone’s own name servers are changed under the domain’s name server settings, not here.');
        }
        if ($type === 'CNAME' && $name === '@') {
            $fail('A CNAME cannot be placed at the zone apex. Use an A/AAAA record instead.');
        }
        $others = $zone->records()->where('name', $name)->when($existing, fn ($q) => $q->whereKeyNot($existing->id));
        if ($type === 'CNAME' && (clone $others)->exists()) {
            $fail('A CNAME must be the only record for its name.');
        }
        if ($type !== 'CNAME' && (clone $others)->where('type', 'CNAME')->exists()) {
            $fail('This name already has a CNAME record; remove it first.');
        }
        if ((clone $others)->where(['type' => $type, 'content' => $content])->exists()) {
            $fail('This record already exists.');
        }

        return ['type' => $type, 'name' => $name, 'content' => $content, 'ttl' => (int) ($d['ttl'] ?? 3600), 'priority' => in_array($type, ['MX', 'SRV'], true) ? (int) $d['priority'] : null];
    }
}
