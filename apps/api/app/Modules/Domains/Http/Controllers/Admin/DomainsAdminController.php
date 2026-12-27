<?php

declare(strict_types=1);

namespace App\Modules\Domains\Http\Controllers\Admin;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Domains\Jobs\RunDomainOperation;
use App\Modules\Domains\Registrar\RegistrarException;
use App\Modules\Domains\Registrar\RegistrarFactory;
use App\Modules\Domains\Services\DomainCapabilities;
use App\Modules\Domains\Services\DomainOperations;
use App\Modules\Domains\Services\DomainRules;
use App\Modules\Orders\Services\Fulfilment;
use App\Modules\Portal\Services\ListQuery;
use App\Modules\Providers\Models\ProviderAccount;
use App\Modules\Provisioning\Models\Service;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Staff domain console: registrar accounts (credentials are write-only), TLD routing, every domain, operations with their
 * redacted registrar call log, and the controls to retry, re-check or abandon an operation. Reading needs services.view,
 * changing anything needs domains.manage, and registrar credentials need providers.manage.
 */
final class DomainsAdminController
{
    private const CREDENTIALS = ['dnsimple' => ['api_token', 'account_id']];

    public function __construct(private readonly DomainOperations $ops, private readonly AuditLogger $audit) {}

    public function registrars(): JsonResponse
    {
        $rows = ProviderAccount::query()->with('provider')->whereHas('provider', fn ($q) => $q->where('type', 'registrar'))->orderBy('label')->get();

        return ApiResponse::ok($rows->map(fn (ProviderAccount $a) => $this->account($a))->all());
    }

    public function storeRegistrar(Request $request): JsonResponse
    {
        $d = $request->validate(['adapter' => ['required', Rule::in(RegistrarFactory::adapters())], 'label' => ['required', 'string', 'max:120'], 'endpoint' => ['nullable', 'string', 'max:255'],
            'credentials' => ['required', 'array'], 'requests_per_minute' => ['nullable', 'integer', 'min:1', 'max:6000'], 'verify_tls' => ['nullable', 'boolean']]);
        $this->checkCredentials($d['adapter'], (array) $d['credentials']);
        $provider = DB::table('providers')->where(['adapter' => $d['adapter'], 'type' => 'registrar'])->first() ?? throw ApiException::make('domains.provider_missing', 'Run the providers seeder first.', 409);
        $a = ProviderAccount::query()->create(['provider_id' => $provider->id, 'label' => $d['label'], 'endpoint' => $d['endpoint'] ?? null, 'credentials' => $this->clean((array) $d['credentials']),
            'requests_per_minute' => $d['requests_per_minute'] ?? 60, 'verify_tls' => $d['verify_tls'] ?? true, 'status' => 'active']);
        $this->audit->record('domains.registrar_created', $a, null, ['label' => $a->label, 'adapter' => $d['adapter']]);

        return ApiResponse::created($this->account($a->load('provider')));
    }

    public function updateRegistrar(Request $request, string $account): JsonResponse
    {
        $a = $this->registrar($account);
        $d = $request->validate(['label' => ['sometimes', 'string', 'max:120'], 'endpoint' => ['sometimes', 'nullable', 'string', 'max:255'], 'credentials' => ['sometimes', 'array'],
            'requests_per_minute' => ['sometimes', 'integer', 'min:1', 'max:6000'], 'verify_tls' => ['sometimes', 'boolean'], 'status' => ['sometimes', Rule::in(['active', 'disabled'])]]);
        if (isset($d['credentials'])) {
            $merged = array_merge((array) $a->credentials, array_filter((array) $d['credentials'], fn ($v) => $v !== null && $v !== ''));
            $this->checkCredentials((string) $a->provider?->adapter, $merged);
            $d['credentials'] = $this->clean($merged, (array) $a->credentials);
        }
        $a->forceFill($d + (isset($d['credentials']) ? ['last_check_ok' => null] : []))->save();
        $this->audit->record('domains.registrar_updated', $a, null, array_diff_key($d, ['credentials' => 1]) + (isset($d['credentials']) ? ['credentials' => 'changed'] : []));

        return ApiResponse::ok($this->account($a->refresh()->load('provider')));
    }

    public function verifyRegistrar(string $account): JsonResponse
    {
        $a = $this->registrar($account);
        try {
            $r = RegistrarFactory::for($a)->verify();
            $a->forceFill(['last_check_ok' => true, 'last_health_at' => now(), 'last_health_message' => 'OK: '.$r['detail'], 'status' => $a->status === 'error' ? 'active' : $a->status])->save();
        } catch (RegistrarException $e) {
            $a->forceFill(['last_check_ok' => false, 'last_health_at' => now(), 'last_health_message' => $e->getMessage(), 'status' => $e->kind === 'config' && $a->status === 'active' ? 'error' : $a->status])->save();
        }

        return ApiResponse::ok($this->account($a->refresh()->load('provider')));
    }

    /** Issues a new webhook secret and returns the URL once. Only the secret's presence is shown afterwards. */
    public function rotateWebhook(string $account): JsonResponse
    {
        $a = $this->registrar($account);
        $secret = Str::random((int) config('nelsis.domains.webhook_secret_bytes', 32) * 2);
        $a->forceFill(['credentials' => array_merge((array) $a->credentials, ['webhook_secret' => $secret])])->save();
        $this->audit->record('domains.webhook_rotated', $a, null, ['account' => $a->label]);
        $base = rtrim((string) config('app.url'), '/');

        return ApiResponse::ok(['url' => "{$base}/api/v1/webhooks/domains/{$a->id}/{$secret}", 'note' => 'Register this HTTPS URL with the registrar. It is shown once.']);
    }

    public function tlds(Request $request): JsonResponse
    {
        $q = DB::table('tlds as t')->leftJoin('provider_accounts as a', 'a.id', '=', 't.registrar_account_id')
            ->when($request->query('search'), fn ($w, $s) => $w->where('t.tld', 'ilike', ListQuery::like((string) $s)))->orderBy('t.sort')->orderBy('t.tld')
            ->select('t.*', 'a.label as registrar_label');

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request))->through(fn ($t) => [
            'id' => $t->id, 'tld' => $t->tld, 'active' => (bool) $t->active, 'manual' => (bool) $t->manual, 'registrar_account_id' => $t->registrar_account_id, 'registrar' => $t->registrar_label,
            'privacy_available' => (bool) $t->privacy_available, 'dnssec_supported' => (bool) $t->dnssec_supported, 'lock_supported' => (bool) $t->lock_supported,
            'requires_extended_attributes' => (bool) $t->requires_extended_attributes, 'min_years' => (int) $t->min_years, 'max_years' => (int) $t->max_years, 'registry_rules' => json_decode((string) $t->registry_rules, true),
            'domains' => DB::table('domains')->where('tld_id', $t->id)->count(),
        ]));
    }

    public function updateTld(Request $request, string $tld): JsonResponse
    {
        $row = DB::table('tlds')->where('id', $tld)->first() ?? throw ApiException::make('domains.tld_not_found', 'TLD not found.', 404);
        $d = $request->validate(['registrar_account_id' => ['sometimes', 'nullable', 'string', 'size:26'], 'manual' => ['sometimes', 'boolean'], 'active' => ['sometimes', 'boolean'], 'privacy_available' => ['sometimes', 'boolean'],
            'dnssec_supported' => ['sometimes', 'boolean'], 'lock_supported' => ['sometimes', 'boolean'], 'requires_extended_attributes' => ['sometimes', 'boolean'], 'registry_rules' => ['sometimes', 'nullable', 'array']]);
        if (! empty($d['registrar_account_id'])) {
            $this->registrar($d['registrar_account_id']);
        }
        if (isset($d['registry_rules'])) {
            $d['registry_rules'] = json_encode($d['registry_rules']);
        }
        DB::table('tlds')->where('id', $row->id)->update($d + ['updated_at' => now()]);
        $this->audit->record('domains.tld_updated', null, null, ['tld' => $row->tld] + $d);

        return ApiResponse::ok(['id' => $row->id, 'updated' => array_keys($d)]);
    }

    public function domains(Request $request): JsonResponse
    {
        $f = $request->validate(['search' => ['sometimes', 'nullable', 'string', 'max:100'], 'status' => ['sometimes', 'nullable', 'string', 'max:32'], 'problem' => ['sometimes', 'nullable', 'boolean'], 'organization' => ['sometimes', 'nullable', 'string', 'size:26']]);
        $q = DB::table('domains as d')->join('organizations as o', 'o.id', '=', 'd.organization_id')->leftJoin('provider_accounts as a', 'a.id', '=', 'd.registrar_account_id')
            ->when($f['search'] ?? null, fn ($w, $s) => $w->where('d.fqdn', 'ilike', ListQuery::like($s)))->when($f['status'] ?? null, fn ($w, $s) => $w->where('d.status', $s))
            ->when($f['organization'] ?? null, fn ($w, $s) => $w->where('d.organization_id', $s))
            ->when(! empty($f['problem']), fn ($w) => $w->where(fn ($x) => $x->whereNotNull('d.sync_error')->orWhereIn('d.status', ['expired', 'redemption', 'pending_delete'])
                ->orWhereExists(fn ($e) => $e->select(DB::raw(1))->from('domain_operations as p')->whereColumn('p.domain_id', 'd.id')->whereIn('p.status', ['failed', 'needs_review']))))
            ->select('d.*', 'o.name as organization_name', 'a.label as registrar_label');
        ListQuery::sort($q, $request, ['fqdn' => 'd.fqdn', 'expires_at' => 'd.expires_at', 'status' => 'd.status'], 'expires_at');

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request))->through(fn ($d) => $this->domainRow($d)));
    }

    public function domain(string $domain): JsonResponse
    {
        $d = $this->find($domain);
        $org = DB::table('organizations')->where('id', $d->organization_id)->value('name');

        return ApiResponse::ok($this->domainRow($d) + [
            'organization_name' => $org, 'nameservers' => json_decode((string) $d->nameservers, true) ?: [], 'capabilities' => DomainCapabilities::for($d), 'tld' => DB::table('tlds')->where('id', $d->tld_id)->value('tld'),
            'contacts' => DB::table('domain_contacts')->where('domain_id', $d->id)->orderBy('role')->get(['role', 'name', 'organization', 'email', 'phone', 'country_code', 'registrar_contact_ref', 'updated_at']),
            'operations' => DB::table('domain_operations')->where('domain_id', $d->id)->orderByDesc('created_at')->limit(25)->get()->map(fn ($o) => $this->operation($o)),
            'zone' => DB::table('dns_zones')->where('domain_id', $d->id)->first(['id', 'status']),
            'transfer' => ['ref' => $d->transfer_ref, 'state' => $d->transfer_state, 'message' => $d->transfer_message, 'started_at' => $d->transfer_started_at],
        ]);
    }

    /** Staff-run changes use the same queued operations as customers' (and the same checks). */
    public function action(Request $request, string $domain, string $action): JsonResponse
    {
        $d = $this->find($domain);
        $caps = DomainCapabilities::for($d);
        $in = $request->validate(['value' => ['sometimes', 'nullable'], 'nameservers' => ['sometimes', 'array', 'min:2', 'max:13'], 'nameservers.*' => ['string', 'max:253']]);
        $on = filter_var($in['value'] ?? true, FILTER_VALIDATE_BOOLEAN);
        [$op, $params, $need] = match ($action) {
            'sync' => ['sync', [], null],
            'lock' => ['set_lock', ['on' => $on], 'lock'],
            'privacy' => ['set_privacy', ['on' => $on], 'privacy'],
            'dnssec' => ['set_dnssec', ['on' => $on], 'dnssec'],
            'nameservers' => ['set_nameservers', ['nameservers' => DomainRules::nameservers($d->fqdn, (array) ($in['nameservers'] ?? []))], 'nameservers'],
            'transfer-out' => ['authorize_transfer_out', [], 'transfer_out'],
            'cancel-transfer' => ['cancel_transfer', [], 'transfer_cancel'],
            default => throw ApiException::make('domains.action_unknown', 'Unknown action.', 404),
        };
        if ($need && ! ($caps[$need] ?? false)) {
            throw ApiException::make('domain.unsupported', 'The registrar integration cannot do this for this domain.', 422);
        }
        $row = $this->ops->enqueue($d, $op, $params, null, ['type' => 'staff_users', 'id' => (string) $request->user()->id]);
        $this->audit->record('domains.staff_action', null, null, ['domain' => $d->fqdn, 'action' => $op, 'operation' => $row->id]);

        return ApiResponse::accepted($this->operation($row));
    }

    /** Hand a domain to an automated registrar (for example one registered by hand at a registrar we later connected) and read it back. */
    public function adopt(Request $request, string $domain): JsonResponse
    {
        $d = $this->find($domain);
        $in = $request->validate(['registrar_account_id' => ['required', 'string', 'size:26']]);
        $a = $this->registrar($in['registrar_account_id']);
        DB::table('domains')->where('id', $d->id)->update(['registrar_account_id' => $a->id, 'updated_at' => now()]);
        $this->audit->record('domains.adopted', null, ['registrar_account_id' => $d->registrar_account_id], ['registrar_account_id' => $a->id], ['domain' => $d->fqdn]);
        $row = $this->ops->enqueue(DB::table('domains')->where('id', $d->id)->first(), 'sync', [], null, ['type' => 'staff_users', 'id' => (string) $request->user()->id]);

        return ApiResponse::accepted($this->operation($row));
    }

    public function operations(Request $request): JsonResponse
    {
        $f = $request->validate(['status' => ['sometimes', 'nullable', 'string', 'max:20'], 'action' => ['sometimes', 'nullable', 'string', 'max:40'], 'search' => ['sometimes', 'nullable', 'string', 'max:100']]);
        $q = DB::table('domain_operations')->when($f['status'] ?? null, fn ($w, $s) => $w->where('status', $s))->when($f['action'] ?? null, fn ($w, $s) => $w->where('action', $s))
            ->when($f['search'] ?? null, fn ($w, $s) => $w->where('fqdn', 'ilike', ListQuery::like($s)))->orderByDesc('created_at');

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request))->through(fn ($o) => $this->operation($o)));
    }

    public function operationShow(string $operation): JsonResponse
    {
        $o = $this->op($operation);
        $logs = DB::table('domain_operation_logs')->where('domain_operation_id', $o->id)->orderBy('created_at')->limit(100)->get(['attempt', 'method', 'url', 'status_code', 'duration_ms', 'request_excerpt', 'response_excerpt', 'error', 'created_at']);

        return ApiResponse::ok($this->operation($o) + ['logs' => $logs, 'params' => $this->safeParams((string) $o->params), 'result' => json_decode((string) $o->result, true)]);
    }

    public function retry(string $operation): JsonResponse
    {
        $o = $this->op($operation);
        if (in_array($o->action, ['register', 'transfer_in', 'renew'], true) && $o->status === 'needs_review') {
            throw ApiException::make('domain.operation_state', 'Re-check this against the registrar instead: sending it again could register or charge twice.', 409);
        }
        $this->ops->retry($o->id);
        $this->audit->record('domains.operation_retried', null, null, ['operation' => $o->id, 'domain' => $o->fqdn]);

        return ApiResponse::ok($this->operation($this->op($operation)));
    }

    /** Read the registrar again for an unconfirmed registration, transfer or renewal. Never re-sends the request. */
    public function recheck(string $operation): JsonResponse
    {
        $o = $this->op($operation);
        if (! in_array($o->action, ['register', 'transfer_in', 'renew'], true) || ! in_array($o->status, ['needs_review', 'failed'], true)) {
            throw ApiException::make('domain.operation_state', 'Only an unconfirmed registration, transfer or renewal can be re-checked.', 409);
        }
        DB::table('domain_operations')->where('id', $o->id)->update(['status' => 'queued', 'phase' => 'confirm', 'polls' => 0, 'error' => null, 'error_kind' => null, 'finished_at' => null,
            'created_at' => DB::raw('GREATEST(created_at, now() - interval \'1 hour\')'), 'next_attempt_at' => null, 'updated_at' => now()]);
        RunDomainOperation::dispatch($o->id);
        $this->audit->record('domains.operation_rechecked', null, null, ['operation' => $o->id, 'domain' => $o->fqdn]);

        return ApiResponse::ok($this->operation($this->op($operation)));
    }

    /** Staff checked the registrar by hand and decided the operation did not happen: the order item fails so billing can refund it. */
    public function abandon(Request $request, string $operation): JsonResponse
    {
        $o = $this->op($operation);
        $in = $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']]);
        if (! in_array($o->status, ['needs_review', 'failed'], true)) {
            throw ApiException::make('domain.operation_state', 'Only failed operations or ones waiting for review can be abandoned.', 409);
        }
        DB::table('domain_operations')->where('id', $o->id)->update(['status' => 'cancelled', 'error' => $in['note'], 'finished_at' => now(), 'updated_at' => now()]);
        $p = (array) json_decode((string) $o->params, true);
        $d = $o->domain_id ? DB::table('domains')->where('id', $o->domain_id)->first() : null;
        if (in_array($o->action, ['register', 'transfer_in'], true) && $d?->service_id && ($svc = Service::query()->find($d->service_id)) && $svc->status !== 'active') {
            app(Fulfilment::class)->adapterFailed($svc, 'Our team confirmed with the registrar that this was not completed: '.$in['note']);
        }
        if ($o->action === 'renew' && ! empty($p['order_item_id'])) {
            app(Fulfilment::class)->renewalFailed((string) $p['order_item_id'], 'Our team confirmed with the registrar that this was not completed: '.$in['note']);
        }
        $this->audit->record('domains.operation_abandoned', null, null, ['operation' => $o->id, 'domain' => $o->fqdn, 'note' => $in['note']]);

        return ApiResponse::ok($this->operation($this->op($operation)));
    }

    /** Staff applied a customer's registrant change at the registrar: record it locally from the validated request. */
    public function applyContact(Request $request, string $operation): JsonResponse
    {
        $o = $this->op($operation);
        if ($o->action !== 'update_contacts' || $o->status !== 'needs_review') {
            throw ApiException::make('domain.operation_state', 'This is not a pending contact change.', 409);
        }
        $c = (array) ((array) json_decode((string) $o->params, true))['contact'];
        DB::transaction(function () use ($o, $c) {
            DB::table('domain_contacts')->where(['domain_id' => $o->domain_id, 'role' => 'registrant'])->update([
                'name' => trim($c['first_name'].' '.$c['last_name']), 'organization' => $c['organization'] ?? null, 'email' => $c['email'], 'phone' => $c['phone'], 'line1' => $c['line1'],
                'city' => $c['city'], 'region' => $c['region'] ?? null, 'postal_code' => $c['postal_code'], 'country_code' => $c['country_code'], 'registrar_contact_ref' => null, 'updated_at' => now()]);
            DB::table('domain_operations')->where('id', $o->id)->update(['status' => 'succeeded', 'error' => null, 'finished_at' => now(), 'updated_at' => now()]);
        });
        $this->audit->record('domains.contact_applied', null, null, ['operation' => $o->id, 'domain' => $o->fqdn]);

        return ApiResponse::ok($this->operation($this->op($operation)));
    }

    public function webhookEvents(Request $request): JsonResponse
    {
        return ApiResponse::ok(DB::table('domain_webhook_events')->orderByDesc('created_at')->paginate(ListQuery::perPage($request))
            ->through(fn ($e) => ['id' => $e->id, 'event' => $e->event, 'fqdn' => $e->fqdn, 'status' => $e->status, 'note' => $e->note, 'created_at' => $e->created_at]));
    }

    public function overview(): JsonResponse
    {
        return ApiResponse::ok([
            'domains' => DB::table('domains')->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status'),
            'expiring_30d' => DB::table('domains')->whereIn('status', ['active', 'expiring'])->whereBetween('expires_at', [now(), now()->addDays(30)])->count(),
            'operations_attention' => DB::table('domain_operations')->whereIn('status', ['failed', 'needs_review'])->count(),
            'operations_open' => DB::table('domain_operations')->whereIn('status', ['queued', 'running', 'waiting'])->count(),
            'with_sync_error' => DB::table('domains')->whereNotNull('sync_error')->count(),
            'unrouted_tlds' => DB::table('tlds')->where(['active' => true, 'manual' => false])->whereNull('registrar_account_id')->count(),
        ]);
    }

    private function find(string $id): object
    {
        $d = preg_match('/^[0-9a-z]{26}$/', $id) ? DB::table('domains')->where('id', $id)->first() : null;

        return $d ?? throw ApiException::make('domain.not_found', 'Domain not found.', 404);
    }

    private function op(string $id): object
    {
        $o = preg_match('/^[0-9a-z]{26}$/', $id) ? DB::table('domain_operations')->where('id', $id)->first() : null;

        return $o ?? throw ApiException::make('domain.operation_not_found', 'Operation not found.', 404);
    }

    private function registrar(string $id): ProviderAccount
    {
        $a = ProviderAccount::query()->with('provider')->whereHas('provider', fn ($q) => $q->where('type', 'registrar'))->find($id);

        return $a ?? throw ApiException::make('domains.registrar_not_found', 'Registrar account not found.', 404);
    }

    /** @return array<string, mixed> */
    private function domainRow(object $d): array
    {
        return ['id' => $d->id, 'fqdn' => $d->fqdn, 'organization_id' => $d->organization_id, 'organization_name' => $d->organization_name ?? null, 'status' => $d->status, 'expires_at' => $d->expires_at,
            'registered_at' => $d->registered_at, 'auto_renew' => (bool) $d->auto_renew, 'locked' => (bool) $d->locked, 'privacy' => (bool) $d->privacy, 'dnssec' => (bool) $d->dnssec,
            'registrar_account_id' => $d->registrar_account_id, 'registrar' => $d->registrar_label ?? null, 'registrar_state' => $d->registrar_state, 'registrar_synced_at' => $d->registrar_synced_at, 'sync_error' => $d->sync_error,
            'transfer_state' => $d->transfer_state, 'service_id' => $d->service_id];
    }

    /** @return array<string, mixed> */
    private function operation(object $o): array
    {
        return ['id' => $o->id, 'domain_id' => $o->domain_id, 'fqdn' => $o->fqdn, 'action' => $o->action, 'status' => $o->status, 'phase' => $o->phase, 'attempts' => (int) $o->attempts, 'polls' => (int) $o->polls,
            'error' => $o->error, 'error_kind' => $o->error_kind, 'next_attempt_at' => $o->next_attempt_at, 'created_at' => $o->created_at, 'finished_at' => $o->finished_at, 'registrar_ref' => $o->registrar_ref];
    }

    /** @return array<string, mixed> params with codes removed */
    private function safeParams(string $json): array
    {
        $p = (array) json_decode($json, true);
        unset($p['auth_code_enc']);

        return $p;
    }

    /** @return array<string, mixed> */
    private function account(ProviderAccount $a): array
    {
        $adapter = (string) $a->provider?->adapter;
        $caps = RegistrarFactory::supports($adapter) ? RegistrarFactory::for($a)->capabilities() : [];

        return ['id' => $a->id, 'label' => $a->label, 'adapter' => $adapter, 'provider' => $a->provider?->name, 'endpoint' => $a->endpoint, 'status' => $a->status, 'verify_tls' => $a->verify_tls,
            'requests_per_minute' => $a->requests_per_minute, 'credentials_set' => array_keys(array_filter((array) $a->credentials, fn ($v) => $v !== '' && $v !== null)), 'webhook_configured' => ! empty(((array) $a->credentials)['webhook_secret']),
            'last_check_ok' => $a->last_check_ok, 'last_health_at' => $a->last_health_at?->toIso8601String(), 'last_health_message' => $a->last_health_message, 'rate_limited_until' => $a->rate_limited_until?->toIso8601String(),
            'features' => array_keys(array_filter($caps)), 'tlds' => DB::table('tlds')->where('registrar_account_id', $a->id)->count(), 'domains' => DB::table('domains')->where('registrar_account_id', $a->id)->count()];
    }

    /** @param array<string, mixed> $c */
    private function checkCredentials(string $adapter, array $c): void
    {
        foreach (self::CREDENTIALS[$adapter] ?? [] as $k) {
            if (! isset($c[$k]) || ! is_string($c[$k]) || trim($c[$k]) === '') {
                throw ApiException::make('domains.credentials', "The credential {$k} is required for this registrar.", 422);
            }
        }
        if (isset($c['account_id']) && ! preg_match('/^\d{1,12}$/', trim((string) $c['account_id']))) {
            throw ApiException::make('domains.credentials', 'The DNSimple account id is the number in your account URL.', 422);
        }
    }

    /** @param array<string, mixed> $c @param array<string, mixed> $existing @return array<string, string> only keys the adapters read; the webhook secret survives updates */
    private function clean(array $c, array $existing = []): array
    {
        $keys = array_unique(array_merge(...array_values(self::CREDENTIALS)));
        $out = array_map(fn ($v) => trim((string) $v), array_intersect_key($c, array_flip($keys)));
        if (! empty($existing['webhook_secret'])) {
            $out['webhook_secret'] = (string) $existing['webhook_secret'];
        }

        return $out;
    }
}
