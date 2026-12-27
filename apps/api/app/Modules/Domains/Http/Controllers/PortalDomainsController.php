<?php

declare(strict_types=1);

namespace App\Modules\Domains\Http\Controllers;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Companies\Services\OrganizationContext;
use App\Modules\Domains\Services\DomainCapabilities;
use App\Modules\Domains\Services\DomainOperations;
use App\Modules\Domains\Services\DomainRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Customer domain management: name servers, lock, WHOIS privacy, DNSSEC, transfer out, registrant contact and bulk changes.
 * Every change is a queued registrar operation: the answer is 202 with the operation, and the domain's own fields change
 * only when the registrar has confirmed (see DomainOperations). An unsupported change says so instead of pretending.
 */
final class PortalDomainsController
{
    public function __construct(private readonly DomainOperations $ops, private readonly AuditLogger $audit) {}

    public function operations(Request $request, string $organization, string $domain): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.view');
        $d = $this->find($ctx, $domain);

        return ApiResponse::ok(DB::table('domain_operations')->where('domain_id', $d->id)->orderByDesc('created_at')->limit(30)
            ->get()->map(fn ($o) => $this->present($o)));
    }

    public function nameservers(Request $request, string $organization, string $domain): JsonResponse
    {
        [$ctx, $d] = $this->manage($request, $domain);
        $this->need($d, 'nameservers', 'Name servers cannot be changed online for this domain.');
        $in = $request->validate(['nameservers' => ['required', 'array', 'min:2', 'max:13'], 'nameservers.*' => ['required', 'string', 'max:253']]);
        $ns = DomainRules::nameservers($d->fqdn, $in['nameservers']);

        return $this->queued($ctx, $d, 'set_nameservers', ['nameservers' => $ns], $request);
    }

    public function lock(Request $request, string $organization, string $domain): JsonResponse
    {
        [$ctx, $d] = $this->manage($request, $domain);
        $this->need($d, 'lock', 'The transfer lock cannot be changed online for this domain.');
        $in = $request->validate(['locked' => ['required', 'boolean']]);
        if ($d->status === 'pending_transfer_in') {
            throw ApiException::make('domain.state_invalid', 'The lock can be changed once the domain is active.', 409);
        }

        return $this->queued($ctx, $d, 'set_lock', ['on' => (bool) $in['locked']], $request);
    }

    public function privacy(Request $request, string $organization, string $domain): JsonResponse
    {
        [$ctx, $d] = $this->manage($request, $domain);
        $this->need($d, 'privacy', 'WHOIS privacy is not available for this domain.');
        $in = $request->validate(['privacy' => ['required', 'boolean']]);

        return $this->queued($ctx, $d, 'set_privacy', ['on' => (bool) $in['privacy']], $request);
    }

    public function dnssec(Request $request, string $organization, string $domain): JsonResponse
    {
        [$ctx, $d] = $this->manage($request, $domain);
        $this->need($d, 'dnssec', 'DNSSEC is not available for this domain.');
        $in = $request->validate(['enabled' => ['required', 'boolean']]);

        return $this->queued($ctx, $d, 'set_dnssec', ['on' => (bool) $in['enabled']], $request);
    }

    /** Starts a transfer to another registrar: the registrar unlocks the domain and delivers the code itself. */
    public function transferOut(Request $request, string $organization, string $domain): JsonResponse
    {
        [$ctx, $d] = $this->manage($request, $domain);
        $this->need($d, 'transfer_out', 'Transfers away cannot be started online for this domain.');
        $changedFor = DB::table('domain_operations')->where(['domain_id' => $d->id, 'action' => 'update_contacts', 'status' => 'succeeded'])->max('finished_at');
        if ($why = DomainRules::transferOutBlock($d, $changedFor ?: null)) {
            throw ApiException::make('domain.transfer_blocked', $why, 409);
        }

        return $this->queued($ctx, $d, 'authorize_transfer_out', [], $request, 'The registrar will unlock the domain and email the authorization code to the domain contact.');
    }

    public function cancelTransfer(Request $request, string $organization, string $domain): JsonResponse
    {
        [$ctx, $d] = $this->manage($request, $domain);
        $this->need($d, 'transfer_cancel', 'This transfer cannot be cancelled online.');
        if (! $d->transfer_ref) {
            throw ApiException::make('domain.state_invalid', 'There is no transfer to cancel.', 409);
        }

        return $this->queued($ctx, $d, 'cancel_transfer', [], $request);
    }

    public function contacts(Request $request, string $organization, string $domain): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.view');
        $d = $this->find($ctx, $domain);

        return ApiResponse::ok([
            'contacts' => DB::table('domain_contacts')->where('domain_id', $d->id)->orderBy('role')->get(['role', 'name', 'organization', 'email', 'phone', 'line1', 'city', 'region', 'postal_code', 'country_code', 'updated_at']),
            'pending_change' => (bool) DB::table('domain_operations')->where(['domain_id' => $d->id, 'action' => 'update_contacts'])->whereIn('status', ['needs_review', 'queued'])->exists(),
            'editable_roles' => ['registrant'],
        ]);
    }

    /**
     * Registrant changes are a change of registrant at the registry (ICANN transfer-lock rules apply), and the registrar integration
     * has no verified contact-update call. So the request is validated and recorded for our domains team, who apply it at the registrar.
     */
    public function updateContact(Request $request, string $organization, string $domain): JsonResponse
    {
        [$ctx, $d] = $this->manage($request, $domain);
        $in = $request->validate(['role' => ['required', Rule::in(['registrant'])], 'first_name' => ['required', 'string', 'max:80'], 'last_name' => ['required', 'string', 'max:80'], 'organization' => ['nullable', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190'], 'phone' => ['required', 'string', 'max:32'], 'line1' => ['required', 'string', 'max:190'], 'city' => ['required', 'string', 'max:100'], 'region' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['required', 'string', 'max:20'], 'country_code' => ['required', 'string', 'size:2']]);
        $c = DomainRules::contact($in);
        if (DB::table('domain_operations')->where(['domain_id' => $d->id, 'action' => 'update_contacts'])->whereIn('status', ['needs_review', 'queued'])->exists()) {
            throw ApiException::make('domain.change_pending', 'A contact change for this domain is already waiting for our team.', 409);
        }
        $id = strtolower((string) Str::ulid());
        DB::table('domain_operations')->insert(['id' => $id, 'domain_id' => $d->id, 'organization_id' => $d->organization_id, 'registrar_account_id' => $d->registrar_account_id, 'fqdn' => $d->fqdn, 'action' => 'update_contacts',
            'params' => json_encode(['contact' => $c]), 'status' => 'needs_review', 'phase' => 'review', 'attempts' => 0, 'polls' => 0, 'idempotency_key' => 'contacts:'.$d->id.':'.$id,
            'error' => 'Waiting for our domains team to apply the change at the registrar.', 'requested_by_type' => 'users', 'requested_by_id' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->audit->record('domain.contact_change_requested', null, null, ['domain' => $d->fqdn, 'operation' => $id]);

        return ApiResponse::accepted($this->present(DB::table('domain_operations')->where('id', $id)->first()), ['message' => 'Our domains team will apply this at the registrar and email you. Registries may block transfers of the domain for 60 days after a registrant change.']);
    }

    public function autoRenew(Request $request, string $organization, string $domain): JsonResponse
    {
        [$ctx, $d] = $this->manage($request, $domain);
        $in = $request->validate(['auto_renew' => ['required', 'boolean']]);
        DB::table('domains')->where('id', $d->id)->update(['auto_renew' => (bool) $in['auto_renew'], 'updated_at' => now()]);
        $this->audit->record('domain.auto_renew_changed', null, ['auto_renew' => (bool) $d->auto_renew], ['auto_renew' => (bool) $in['auto_renew']], ['domain' => $d->fqdn]);
        if (DomainCapabilities::for($d)['registrar_auto_renew']) {
            return $this->queued($ctx, $d, 'set_auto_renew', ['on' => (bool) $in['auto_renew']], $request);
        }

        return ApiResponse::ok(['auto_renew' => (bool) $in['auto_renew'], 'note' => 'Auto-renew sends you renewal reminders and a pay link before the expiry date. Your domain is renewed once the renewal is paid.']);
    }

    public function bulk(Request $request, string $organization): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('domains.manage');
        $max = (int) config('nelsis.domains.bulk_max', 100);
        $in = $request->validate(['action' => ['required', Rule::in(['lock', 'unlock', 'privacy_on', 'privacy_off', 'auto_renew_on', 'auto_renew_off', 'nameservers'])],
            'domain_ids' => ['required', 'array', 'min:1', "max:{$max}"], 'domain_ids.*' => ['required', 'string', 'regex:/^[0-9a-z]{26}$/'], 'nameservers' => ['required_if:action,nameservers', 'array', 'min:2', 'max:13'], 'nameservers.*' => ['string', 'max:253']]);
        $ids = array_values(array_unique($in['domain_ids']));
        $domains = DB::table('domains as d')->join('tlds as t', 't.id', '=', 'd.tld_id')->where('d.organization_id', $ctx->organization->id)->whereIn('d.id', $ids)->select('d.*')->get()->keyBy('id');
        $batch = strtolower((string) Str::ulid());
        DB::table('domain_batches')->insert(['id' => $batch, 'organization_id' => $ctx->organization->id, 'action' => $in['action'], 'params' => json_encode(['nameservers' => $in['nameservers'] ?? null]), 'total' => count($ids),
            'created_by_type' => 'users', 'created_by_id' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);
        $actor = ['type' => 'users', 'id' => (string) $request->user()->id];
        $results = [];
        foreach ($ids as $id) {
            $d = $domains->get($id);
            if (! $d) {
                $results[] = ['domain_id' => $id, 'fqdn' => null, 'status' => 'skipped', 'message' => 'Domain not found.'];

                continue;
            }
            try {
                $results[] = ['domain_id' => $id, 'fqdn' => $d->fqdn] + $this->bulkOne($d, $in, $batch, $actor);
            } catch (ApiException $e) {
                $results[] = ['domain_id' => $id, 'fqdn' => $d->fqdn, 'status' => 'skipped', 'message' => $e->getMessage()];
            }
        }
        $this->audit->record('domain.bulk_requested', null, null, ['batch' => $batch, 'action' => $in['action'], 'total' => count($ids)]);

        return ApiResponse::accepted(['batch_id' => $batch, 'results' => $results, 'queued' => count(array_filter($results, fn ($r) => $r['status'] === 'queued'))]);
    }

    public function bulkShow(Request $request, string $organization, string $batch): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.view');
        $b = preg_match('/^[0-9a-z]{26}$/', $batch) ? DB::table('domain_batches')->where(['id' => $batch, 'organization_id' => $ctx->organization->id])->first() : null;
        if (! $b) {
            throw ApiException::make('domain.batch_not_found', 'Batch not found.', 404);
        }
        $ops = DB::table('domain_operations')->where('batch_id', $b->id)->orderBy('fqdn')->get();

        return ApiResponse::ok(['id' => $b->id, 'action' => $b->action, 'total' => (int) $b->total, 'created_at' => $b->created_at,
            'counts' => $ops->countBy('status')->all(), 'operations' => $ops->map(fn ($o) => $this->present($o))]);
    }

    /** @param array<string, mixed> $in @param array{type:string,id:string} $actor @return array<string, mixed> */
    private function bulkOne(object $d, array $in, string $batch, array $actor): array
    {
        $action = $in['action'];
        if ($action === 'auto_renew_on' || $action === 'auto_renew_off') {
            $on = $action === 'auto_renew_on';
            DB::table('domains')->where('id', $d->id)->update(['auto_renew' => $on, 'updated_at' => now()]);

            return ['status' => 'done', 'message' => 'Auto-renew '.($on ? 'on' : 'off').'.'];
        }
        $feature = ['lock' => 'lock', 'unlock' => 'lock', 'privacy_on' => 'privacy', 'privacy_off' => 'privacy', 'nameservers' => 'nameservers'][$action];
        if (! DomainCapabilities::for($d)[$feature]) {
            return ['status' => 'skipped', 'message' => 'Not available for this domain.'];
        }
        [$op, $params] = match ($action) {
            'lock', 'unlock' => ['set_lock', ['on' => $action === 'lock']],
            'privacy_on', 'privacy_off' => ['set_privacy', ['on' => $action === 'privacy_on']],
            default => ['set_nameservers', ['nameservers' => DomainRules::nameservers($d->fqdn, (array) $in['nameservers'])]],
        };
        $row = $this->ops->enqueue($d, $op, $params, "bulk:{$batch}:{$d->id}", $actor, $batch);

        return ['status' => 'queued', 'operation_id' => $row->id];
    }

    /** @param array<string, mixed> $params */
    private function queued(OrganizationContext $ctx, object $d, string $action, array $params, Request $request, ?string $message = null): JsonResponse
    {
        if (DB::table('domain_operations')->where(['domain_id' => $d->id, 'action' => $action])->whereIn('status', ['queued', 'running', 'waiting'])->exists()) {
            throw ApiException::make('domain.change_pending', 'This change is already being applied. Wait for it to finish.', 409);
        }
        $op = $this->ops->enqueue($d, $action, $params, null, ['type' => 'users', 'id' => (string) $request->user()->id]);
        $this->audit->record('domain.change_requested', null, null, ['domain' => $d->fqdn, 'action' => $action, 'operation' => $op->id]);

        return ApiResponse::accepted($this->present($op), $message ? ['message' => $message] : []);
    }

    /** @return array{0: OrganizationContext, 1: object} */
    private function manage(Request $request, string $domain): array
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('domains.manage');

        return [$ctx, $this->find($ctx, $domain)];
    }

    private function need(object $d, string $feature, string $message): void
    {
        if (! DomainCapabilities::for($d)['managed']) {
            throw ApiException::make('domain.registrar_unavailable', 'This change is made by our domains team. Open a support ticket and we will do it for you.', 409);
        }
        if (! DomainCapabilities::for($d)[$feature]) {
            throw ApiException::make('domain.unsupported', $message, 422);
        }
    }

    private function find(OrganizationContext $ctx, string $id): object
    {
        $d = preg_match('/^[0-9a-z]{26}$/', $id) ? DB::table('domains')->where(['organization_id' => $ctx->organization->id, 'id' => $id])->first() : null;

        return $d ?? throw ApiException::make('domain.not_found', 'Domain not found.', 404);
    }

    /** @return array<string, mixed> */
    private function present(object $o): array
    {
        $friendly = match ($o->action) {
            'set_nameservers' => 'Change name servers', 'set_lock' => 'Change transfer lock', 'set_privacy' => 'Change WHOIS privacy', 'set_dnssec' => 'Change DNSSEC', 'set_auto_renew' => 'Change auto-renew',
            'authorize_transfer_out' => 'Authorise transfer away', 'cancel_transfer' => 'Cancel transfer', 'register' => 'Registration', 'transfer_in' => 'Transfer in', 'renew' => 'Renewal',
            'update_contacts' => 'Change registrant details', 'dns_publish' => 'Publish DNS records', 'sync' => 'Refresh from registrar', default => $o->action,
        };

        return ['id' => $o->id, 'action' => $o->action, 'label' => $friendly, 'status' => $o->status, 'message' => $o->status === 'failed' || $o->status === 'needs_review' ? $o->error : null,
            'created_at' => $o->created_at, 'finished_at' => $o->finished_at];
    }
}
