<?php

declare(strict_types=1);

namespace App\Modules\Portal\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Companies\Services\OrganizationContext;
use App\Modules\Domains\Models\Domain;
use App\Modules\Domains\Services\DomainCapabilities;
use App\Modules\Domains\Services\DomainRules;
use App\Modules\Portal\Services\ListQuery;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Domain portfolio. Registrar-side changes (nameservers, lock, privacy, transfers) need a connected
 * registrar; until one exists those fields are read-only and the API says why. Auto-renew is a NELSIS
 * billing setting and can be changed now.
 */
final class DomainController
{
    public function __construct(private readonly TimePresenter $time) {}

    public function index(Request $request): Response
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.view');
        $f = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'nullable', 'string', 'max:32'],
            'tld' => ['sometimes', 'nullable', 'string', 'max:63'],
            'expiring_within' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:365'],
            'auto_renew' => ['sometimes', 'nullable', 'boolean'],
        ]);
        $q = DB::table('domains as d')->join('tlds as t', 't.id', '=', 'd.tld_id')->where('d.organization_id', $ctx->organization->id)
            ->when($f['search'] ?? null, fn ($q, $s) => $q->where('d.fqdn', 'ilike', ListQuery::like($s)))
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('d.status', $s))
            ->when($f['tld'] ?? null, fn ($q, $s) => $q->where('t.tld', $s))
            ->when(isset($f['expiring_within']), fn ($q) => $q->whereBetween('d.expires_at', [now(), now()->addDays((int) $f['expiring_within'])]))
            ->when(array_key_exists('auto_renew', $f) && $f['auto_renew'] !== null, fn ($q) => $q->where('d.auto_renew', (bool) $f['auto_renew']))
            ->select('d.*', 't.tld');
        ListQuery::sort($q, $request, ['fqdn' => 'd.fqdn', 'expires_at' => 'd.expires_at', 'status' => 'd.status'], 'expires_at');

        if (ListQuery::wantsCsv($request)) {
            return ListQuery::csv('domains', ['Domain', 'Status', 'Registered', 'Expires', 'Auto-renew', 'Locked', 'Privacy'], (function () use ($q) {
                foreach ($q->limit(ListQuery::CSV_LIMIT)->cursor() as $d) {
                    yield [$d->fqdn, $d->status, $this->iso($d->registered_at), $this->iso($d->expires_at), $d->auto_renew ? 'yes' : 'no', $d->locked ? 'yes' : 'no', $d->privacy ? 'yes' : 'no'];
                }
            })());
        }

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request))->through(fn ($d) => $this->present($d)), [
            'tlds' => DB::table('domains as d')->join('tlds as t', 't.id', '=', 'd.tld_id')->where('d.organization_id', $ctx->organization->id)->distinct()->orderBy('t.tld')->pluck('t.tld'),
        ]);
    }

    public function show(Request $request, string $organization, string $domain): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.view');
        $d = $this->find($ctx, $domain);
        $zone = DB::table('dns_zones')->where(['organization_id' => $ctx->organization->id, 'domain_id' => $d->id])->first(['id', 'status']);
        $caps = DomainCapabilities::for($d);

        return ApiResponse::ok($this->present($d) + [
            'nameservers' => json_decode((string) $d->nameservers, true) ?: [],
            'contacts' => DB::table('domain_contacts')->where('domain_id', $d->id)->orderBy('role')
                ->get(['role', 'name', 'organization', 'email', 'country_code']),
            'dns_zone' => $zone ? ['id' => $zone->id, 'status' => $zone->status] : null,
            'registrar_connected' => $caps['managed'],
            'capabilities' => $caps,
            'dnssec' => (bool) $d->dnssec,
            'transfer' => $d->transfer_ref || $d->transfer_state ? ['state' => $d->transfer_state, 'message' => $d->transfer_message, 'started_at' => $this->iso($d->transfer_started_at)] : null,
            'transfer_out_authorized_at' => $this->iso($d->transfer_out_authorized_at),
            'transfer_out_blocked' => $caps['transfer_out'] ? DomainRules::transferOutBlock($d, DB::table('domain_operations')->where(['domain_id' => $d->id, 'action' => 'update_contacts', 'status' => 'succeeded'])->max('finished_at')) : null,
            'renewal' => ['allowed' => $caps['renew'], 'max_years' => $caps['renew'] ? DomainRules::maxRenewYears($d->expires_at ? CarbonImmutable::parse($d->expires_at) : null, (int) DB::table('tlds')->where('id', $d->tld_id)->value('max_years')) : 0],
            'pending_changes' => DB::table('domain_operations')->where('domain_id', $d->id)->whereIn('status', ['queued', 'running', 'waiting'])->whereNotIn('action', ['sync', 'dns_publish'])->pluck('action'),
            'needs_attention' => $d->sync_error !== null || DB::table('domain_operations')->where('domain_id', $d->id)->whereIn('status', ['failed', 'needs_review'])->whereNotIn('action', ['sync'])->exists(),
            'last_synced_at' => $this->iso($d->registrar_synced_at),
            'can_manage' => $ctx->can('domains.manage'),
        ]);
    }

    public function update(Request $request, string $organization, string $domain): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('domains.manage');
        $data = $request->validate([
            'auto_renew' => ['sometimes', 'boolean'],
            'locked' => ['sometimes', 'boolean'],
            'privacy' => ['sometimes', 'boolean'],
            'nameservers' => ['sometimes', 'array'],
        ]);
        if (array_intersect(array_keys($data), ['locked', 'privacy', 'nameservers']) !== []) {
            if (! DomainCapabilities::for($this->find($ctx, $domain))['managed']) {
                throw ApiException::make('domain.registrar_unavailable', 'Registrar changes (lock, privacy, nameservers) are made by our domains team for this domain. Open a support ticket and we will make the change.', 409);
            }
            throw ApiException::make('domain.use_endpoint', 'Use the lock, privacy and nameservers endpoints: each change is confirmed by the registrar before it shows here.', 422);
        }
        $model = Domain::query()->where('organization_id', $ctx->organization->id)->findOrFail($this->find($ctx, $domain)->id);
        $model->update(array_intersect_key($data, ['auto_renew' => 1]));

        return $this->show($request, $organization, $domain);
    }

    private function find(OrganizationContext $ctx, string $id): object
    {
        $d = preg_match('/^[0-9a-z]{26}$/', $id)
            ? DB::table('domains as d')->join('tlds as t', 't.id', '=', 'd.tld_id')->where(['d.organization_id' => $ctx->organization->id, 'd.id' => $id])->select('d.*', 't.tld')->first()
            : null;

        return $d ?? throw ApiException::make('domain.not_found', 'Domain not found.', 404);
    }

    /** @return array<string, mixed> */
    private function present(object $d): array
    {
        $expires = $d->expires_at ? CarbonImmutable::parse($d->expires_at) : null;

        return [
            'id' => $d->id, 'fqdn' => $d->fqdn, 'tld' => $d->tld, 'status' => $d->status, 'service_id' => $d->service_id,
            'registered_at' => $this->iso($d->registered_at), 'expires_at' => $this->iso($d->expires_at),
            'days_to_expiry' => $expires ? (int) floor(now()->diffInDays($expires, false)) : null,
            'auto_renew' => (bool) $d->auto_renew, 'locked' => (bool) $d->locked, 'privacy' => (bool) $d->privacy,
        ];
    }

    private function iso(?string $ts): ?string
    {
        return $ts ? $this->time->iso(CarbonImmutable::parse($ts)) : null;
    }
}
