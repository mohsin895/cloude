<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Http\Controllers\Admin;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Integrations\Catalog\ProviderCatalog;
use App\Modules\Integrations\Models\IntegrationAlert;
use App\Modules\Integrations\Models\IntegrationConnection;
use App\Modules\Integrations\Models\IntegrationHealthCheck;
use App\Modules\Integrations\Models\IntegrationLog;
use App\Modules\Integrations\Models\IntegrationProvider;
use App\Modules\Integrations\Services\ConnectionService;
use App\Modules\Integrations\Services\ConnectionTester;
use App\Modules\Integrations\Services\HealthMonitor;
use App\Modules\Integrations\Services\NativeStatus;
use App\Modules\Integrations\Services\UrlGuard;
use App\Modules\Management\Services\SettingsRegistry;
use App\Modules\Portal\Services\ListQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** The integration center: provider directory, connections with encrypted credentials, tests, health, logs and alerts. */
final class IntegrationAdminController
{
    public function __construct(private readonly ConnectionService $connections, private readonly ConnectionTester $tester, private readonly HealthMonitor $monitor) {}

    /** Overview: what needs attention across every connection. */
    public function overview(): JsonResponse
    {
        $byStatus = IntegrationConnection::query()->selectRaw('status, enabled, count(*) as n')->groupBy('status', 'enabled')->get();
        $cats = [];
        foreach (ProviderCatalog::CATEGORIES as $key => $label) {
            $providers = IntegrationProvider::query()->where('category', $key)->get(['id', 'enabled', 'linked']);
            $conns = IntegrationConnection::query()->whereIn('provider_id', $providers->pluck('id'))->get(['status', 'enabled']);
            $cats[] = ['key' => $key, 'label' => $label, 'providers' => $providers->count(), 'native' => $providers->filter(fn ($p) => ($p->linked['module'] ?? null) !== null)->count(), 'connections' => $conns->count(),
                'enabled' => $conns->where('enabled', true)->count(), 'down' => $conns->where('status', 'down')->count(), 'degraded' => $conns->where('status', 'degraded')->count()];
        }
        $webhooks = DB::table('webhook_deliveries')->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return ApiResponse::ok([
            'connections' => ['total' => $byStatus->sum('n'), 'enabled' => $byStatus->where('enabled', true)->sum('n'), 'healthy' => $byStatus->where('status', 'healthy')->sum('n'), 'degraded' => $byStatus->where('status', 'degraded')->sum('n'),
                'down' => $byStatus->where('status', 'down')->sum('n'), 'untested' => $byStatus->where('status', 'untested')->sum('n')],
            'open_alerts' => IntegrationAlert::query()->where('status', '<>', 'resolved')->count(),
            'webhooks' => ['retrying' => (int) ($webhooks['retrying'] ?? 0), 'failed' => (int) ($webhooks['failed'] ?? 0), 'pending' => (int) ($webhooks['pending'] ?? 0), 'delivered' => (int) ($webhooks['delivered'] ?? 0),
                'platform_endpoints' => DB::table('webhook_endpoints')->whereNull('organization_id')->count(), 'customer_endpoints' => DB::table('webhook_endpoints')->whereNotNull('organization_id')->count()],
            'categories' => $cats,
            'errors_24h' => IntegrationLog::query()->where('level', 'error')->where('created_at', '>=', now()->subDay())->count(),
            'interval_minutes' => SettingsRegistry::int('integrations', 'health_interval_minutes'),
        ]);
    }

    public function directory(Request $request): JsonResponse
    {
        $q = IntegrationProvider::query()->withCount('connections')->when($request->query('category'), fn ($w, $c) => $w->where('category', $c))
            ->when($request->query('search'), fn ($w, $s) => $w->where(fn ($x) => $x->where('name', 'ilike', "%{$s}%")->orWhere('slug', 'ilike', "%{$s}%")))->orderBy('category')->orderBy('name');

        return ApiResponse::ok($q->get()->map(fn (IntegrationProvider $p) => $this->provider($p))->all(), ['categories' => ProviderCatalog::CATEGORIES]);
    }

    public function provider_(string $slug): JsonResponse
    {
        $p = IntegrationProvider::query()->where('slug', $slug)->firstOrFail();

        return ApiResponse::ok(array_merge($this->provider($p), ['connections' => $p->connections()->orderBy('label')->get()->map(fn (IntegrationConnection $c) => $this->connection($c, $p))->all()]));
    }

    public function updateProvider(Request $request, string $slug): JsonResponse
    {
        $p = IntegrationProvider::query()->where('slug', $slug)->firstOrFail();
        $d = $request->validate([
            'enabled' => ['sometimes', 'boolean'], 'base_url' => ['sometimes', 'nullable', 'url:https', 'max:300'], 'default_version' => ['sometimes', 'nullable', 'string', 'max:30'],
            'versions' => ['sometimes', 'array', 'max:20'], 'versions.*.version' => ['required_with:versions', 'string', 'max:30'], 'versions.*.status' => ['required_with:versions', Rule::in(['current', 'deprecated', 'retired', 'preview'])], 'versions.*.note' => ['nullable', 'string', 'max:200'],
            'health.method' => ['sometimes', Rule::in(['GET', 'POST', 'HEAD'])], 'health.path' => ['sometimes', 'string', 'max:300', 'starts_with:/'],
        ]);
        if (isset($d['base_url'])) {
            UrlGuard::check(str_replace('{version}', 'v1', $d['base_url']));
        }
        if (isset($d['versions'])) {
            $versions = array_column($d['versions'], 'version');
            if (isset($d['default_version']) && ! in_array($d['default_version'], $versions, true) || (! isset($d['default_version']) && $p->default_version !== null && ! in_array($p->default_version, $versions, true))) {
                throw ApiException::make('integration.version_unknown', 'The default version must be one of the listed versions.', 422);
            }
        }
        $fill = collect($d)->only(['enabled', 'base_url', 'default_version', 'versions'])->all();
        if (isset($d['health'])) {
            $fill['health'] = array_merge($p->health ?? ['expect' => '2xx'], $d['health']);
        }
        $p->fill($fill)->save();

        return ApiResponse::ok($this->provider($p->loadCount('connections')));
    }

    public function createProvider(Request $request): JsonResponse
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'category' => ['required', Rule::in(array_keys(ProviderCatalog::CATEGORIES))], 'description' => ['nullable', 'string', 'max:500'],
            'base_url' => ['required', 'url:https', 'max:300'], 'docs_url' => ['nullable', 'url:https', 'max:300'], 'auth_style' => ['required', Rule::in(['bearer', 'header', 'basic', 'query'])], 'header_name' => ['required_if:auth_style,header', 'nullable', 'string', 'max:60', 'regex:/^[A-Za-z0-9-]+$/'],
            'health_path' => ['required', 'string', 'starts_with:/', 'max:300'], 'version' => ['nullable', 'string', 'max:30'],
        ]);
        UrlGuard::check(str_replace('{version}', 'v1', $d['base_url']));
        $style = $d['auth_style'];
        $auth = match ($style) {
            'basic' => ['style' => 'basic', 'user_field' => 'username', 'pass_field' => 'password', 'fields' => [['key' => 'username', 'label' => 'Username', 'secret' => false], ['key' => 'password', 'label' => 'Password', 'secret' => true]]],
            'header' => ['style' => 'header', 'header' => $d['header_name'], 'prefix' => '', 'secret_field' => 'api_key', 'fields' => [['key' => 'api_key', 'label' => 'API key', 'secret' => true]]],
            'query' => ['style' => 'query', 'query' => ['api_key' => 'api_key'], 'secret_field' => 'api_key', 'fields' => [['key' => 'api_key', 'label' => 'API key', 'secret' => true]]],
            default => ['style' => 'bearer', 'secret_field' => 'api_token', 'fields' => [['key' => 'api_token', 'label' => 'API token', 'secret' => true]]],
        };
        $p = IntegrationProvider::query()->create([
            'slug' => 'custom-'.Str::slug($d['name']).'-'.Str::lower(Str::random(4)), 'name' => $d['name'], 'category' => $d['category'], 'description' => $d['description'] ?? null, 'docs_url' => $d['docs_url'] ?? null,
            'auth' => $auth, 'base_url' => rtrim($d['base_url'], '/'), 'versions' => isset($d['version']) ? [['version' => $d['version'], 'status' => 'current', 'note' => '']] : [], 'default_version' => $d['version'] ?? null,
            'health' => ['method' => 'GET', 'path' => $d['health_path'], 'expect' => '2xx'], 'probes' => [], 'capabilities' => [], 'enabled' => true, 'is_custom' => true,
        ]);

        return ApiResponse::created($this->provider($p->loadCount('connections')));
    }

    public function connectionIndex(Request $request): JsonResponse
    {
        $q = IntegrationConnection::query()->with('provider')->join('integration_providers as p', 'p.id', '=', 'integration_connections.provider_id')->select('integration_connections.*')
            ->when($request->query('category'), fn ($w, $c) => $w->where('p.category', $c))->when($request->query('status'), fn ($w, $s) => $w->whereIn('integration_connections.status', explode(',', (string) $s)))
            ->when($request->query('environment'), fn ($w, $e) => $w->where('integration_connections.environment', $e))
            ->when($request->query('search'), fn ($w, $s) => $w->where(fn ($x) => $x->where('integration_connections.label', 'ilike', "%{$s}%")->orWhere('p.name', 'ilike', "%{$s}%")));
        ListQuery::sort($q, $request, ['label' => 'integration_connections.label', 'provider' => 'p.name', 'status' => 'integration_connections.status', 'tested' => 'integration_connections.last_tested_at'], 'provider');
        $page = $q->paginate(ListQuery::perPage($request));

        return ApiResponse::ok(collect($page->items())->map(fn (IntegrationConnection $c) => $this->connection($c, $c->provider))->all(), ['pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]]);
    }

    public function connectionShow(string $id): JsonResponse
    {
        $c = IntegrationConnection::query()->with('provider')->findOrFail($id);
        $checks = IntegrationHealthCheck::query()->where('connection_id', $c->id)->orderByDesc('checked_at')->limit(30)->get(['ok', 'status_code', 'latency_ms', 'message', 'checked_at']);

        return ApiResponse::ok($this->connection($c, $c->provider, true) + ['health' => $this->monitor->summary($c), 'checks' => $checks->map(fn ($h) => ['ok' => $h->ok, 'status_code' => $h->status_code, 'latency_ms' => $h->latency_ms, 'message' => $h->message, 'checked_at' => $h->checked_at?->toIso8601String()])->all()]);
    }

    public function connectionStore(Request $request): JsonResponse
    {
        $d = $request->validate([
            'provider' => ['required', 'string', 'exists:integration_providers,slug'], 'label' => ['required', 'string', 'max:120'], 'environment' => ['sometimes', Rule::in(['sandbox', 'production'])],
            'api_version' => ['nullable', 'string', 'max:30'], 'base_url' => ['nullable', 'string', 'max:300'], 'credentials' => ['sometimes', 'array'], 'credentials.*' => ['nullable', 'string', 'max:2000'],
        ]);
        $p = IntegrationProvider::query()->where('slug', $d['provider'])->firstOrFail();
        /** @var StaffUser $staff */
        $staff = $request->user();
        $c = $this->connections->create($p, $d, $d['credentials'] ?? [], $staff);

        return ApiResponse::created($this->connection($c->load('provider'), $p, true));
    }

    public function connectionUpdate(Request $request, string $id): JsonResponse
    {
        $c = IntegrationConnection::query()->with('provider')->findOrFail($id);
        $d = $request->validate([
            'label' => ['sometimes', 'string', 'max:120'], 'environment' => ['sometimes', Rule::in(['sandbox', 'production'])], 'api_version' => ['sometimes', 'nullable', 'string', 'max:30'],
            'base_url' => ['sometimes', 'nullable', 'string', 'max:300'], 'credentials' => ['sometimes', 'array'], 'credentials.*' => ['nullable', 'string', 'max:2000'],
        ]);
        /** @var StaffUser $staff */
        $staff = $request->user();
        $c = $this->connections->update($c, $d, $d['credentials'] ?? null, $staff);

        return ApiResponse::ok($this->connection($c, $c->provider, true));
    }

    public function connectionTest(Request $request, string $id): JsonResponse
    {
        $c = IntegrationConnection::query()->with('provider')->findOrFail($id);
        $d = $request->validate(['detect_capabilities' => ['sometimes', 'boolean']]);
        $r = $this->tester->run($c, (bool) ($d['detect_capabilities'] ?? true));

        return ApiResponse::ok(['ok' => $r['ok'], 'status_code' => $r['status'], 'latency_ms' => $r['ms'] ?: null, 'message' => $r['message'], 'capabilities' => $r['capabilities']] + ['connection' => $this->connection($c->refresh()->load('provider'), $c->provider)]);
    }

    public function connectionEnable(string $id): JsonResponse
    {
        return $this->toggle($id, true);
    }

    public function connectionDisable(string $id): JsonResponse
    {
        return $this->toggle($id, false);
    }

    public function rotateInboundSecret(string $id): JsonResponse
    {
        $c = IntegrationConnection::query()->with('provider')->findOrFail($id);
        $secret = 'whsec_'.Str::random(40);
        $c->forceFill(['webhook_secret' => $secret])->save();

        return ApiResponse::ok(['webhook_secret' => $secret, 'note' => 'Shown once. Sign inbound requests with HMAC-SHA256 of the raw body using this secret in the X-Nelsis-Signature header.']);
    }

    public function connectionDestroy(string $id): JsonResponse
    {
        $c = IntegrationConnection::query()->findOrFail($id);
        if ($c->enabled) {
            throw ApiException::make('integration.disable_first', 'Disable the connection before deleting it.', 409);
        }
        $c->delete();

        return ApiResponse::noContent();
    }

    public function logs(Request $request): JsonResponse
    {
        $d = $request->validate(['connection' => ['nullable', 'string', 'size:26'], 'level' => ['nullable', Rule::in(['info', 'warning', 'error'])], 'direction' => ['nullable', Rule::in(['inbound', 'outbound', 'system'])], 'search' => ['nullable', 'string', 'max:100'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $q = DB::table('integration_logs as l')->leftJoin('integration_connections as c', 'c.id', '=', 'l.connection_id')->leftJoin('integration_providers as p', 'p.id', '=', 'l.provider_id')
            ->when($d['connection'] ?? null, fn ($w, $v) => $w->where('l.connection_id', $v))->when($d['level'] ?? null, fn ($w, $v) => $w->where('l.level', $v))->when($d['direction'] ?? null, fn ($w, $v) => $w->where('l.direction', $v))
            ->when($d['from'] ?? null, fn ($w, $v) => $w->where('l.created_at', '>=', $v))->when($d['to'] ?? null, fn ($w, $v) => $w->where('l.created_at', '<', now()->parse($v)->addDay()))
            ->when($d['search'] ?? null, fn ($w, $v) => $w->where(fn ($x) => $x->where('l.event', 'ilike', "%{$v}%")->orWhere('l.message', 'ilike', "%{$v}%")))
            ->orderByDesc('l.created_at')->select('l.*', 'c.label as connection_label', 'p.name as provider_name');
        $page = $q->paginate(ListQuery::perPage($request));

        return ApiResponse::ok(collect($page->items())->map(fn ($l) => ['id' => $l->id, 'connection_id' => $l->connection_id, 'connection' => $l->connection_label, 'provider' => $l->provider_name, 'direction' => $l->direction, 'event' => $l->event, 'level' => $l->level,
            'status_code' => $l->status_code, 'duration_ms' => $l->duration_ms, 'message' => $l->message, 'context' => json_decode((string) ($l->context ?? 'null'), true), 'created_at' => (string) $l->created_at])->all(),
            ['pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]]);
    }

    public function alerts(Request $request): JsonResponse
    {
        $q = DB::table('integration_alerts as a')->leftJoin('integration_connections as c', 'c.id', '=', 'a.connection_id')->leftJoin('integration_providers as p', 'p.id', '=', 'c.provider_id')
            ->when($request->query('status'), fn ($w, $s) => $w->whereIn('a.status', explode(',', (string) $s)), fn ($w) => $w->where('a.status', '<>', 'resolved'))->orderByRaw("case a.severity when 'critical' then 0 else 1 end")->orderByDesc('a.opened_at')
            ->select('a.*', 'c.label as connection_label', 'p.name as provider_name');
        $page = $q->paginate(ListQuery::perPage($request));

        return ApiResponse::ok(collect($page->items())->map(fn ($a) => ['id' => $a->id, 'kind' => $a->kind, 'severity' => $a->severity, 'status' => $a->status, 'message' => $a->message, 'connection_id' => $a->connection_id,
            'connection' => $a->connection_label ? $a->provider_name.' · '.$a->connection_label : null, 'opened_at' => (string) $a->opened_at, 'acknowledged_at' => $a->acknowledged_at, 'resolved_at' => $a->resolved_at])->all(),
            ['pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]]);
    }

    public function acknowledgeAlert(Request $request, string $id): JsonResponse
    {
        $a = IntegrationAlert::query()->findOrFail($id);
        if ($a->status === 'open') {
            $a->forceFill(['status' => 'acknowledged', 'acknowledged_by' => $request->user()?->getAuthIdentifier(), 'acknowledged_at' => now()])->save();
        }

        return ApiResponse::ok(['id' => $a->id, 'status' => $a->status]);
    }

    public function resolveAlert(string $id): JsonResponse
    {
        $a = IntegrationAlert::query()->findOrFail($id);
        $a->forceFill(['status' => 'resolved', 'resolved_at' => now()])->save();

        return ApiResponse::ok(['id' => $a->id, 'status' => $a->status]);
    }

    private function toggle(string $id, bool $on): JsonResponse
    {
        $c = $this->connections->setEnabled(IntegrationConnection::query()->with('provider')->findOrFail($id), $on);

        return ApiResponse::ok($this->connection($c, $c->provider, true));
    }

    /** @return array<string, mixed> */
    private function provider(IntegrationProvider $p): array
    {
        $versions = $p->versions;

        return ['id' => $p->id, 'slug' => $p->slug, 'name' => $p->name, 'category' => $p->category, 'category_label' => ProviderCatalog::CATEGORIES[$p->category] ?? $p->category, 'description' => $p->description, 'website' => $p->website, 'docs_url' => $p->docs_url,
            'auth_style' => $p->auth['style'] ?? 'none', 'fields' => array_map(fn ($f) => ['key' => $f['key'], 'label' => $f['label'], 'secret' => (bool) ($f['secret'] ?? false), 'required' => (bool) ($f['required'] ?? true)], $p->auth['fields'] ?? []),
            'base_url' => $p->base_url, 'versions' => $versions, 'default_version' => $p->default_version, 'health' => $p->health, 'capabilities' => $p->capabilities, 'probes' => array_keys($p->probes ?? []),
            'webhook' => $p->webhook, 'linked' => $p->linked, 'native_status' => NativeStatus::for($p), 'enabled' => $p->enabled, 'is_custom' => $p->is_custom, 'connections' => (int) ($p->connections_count ?? 0),
            'testable' => ($p->linked['module'] ?? null) === null && $p->health !== null];
    }

    /** @return array<string, mixed> */
    private function connection(IntegrationConnection $c, IntegrationProvider $p, bool $detail = false): array
    {
        $version = collect($p->versions)->firstWhere('version', $c->api_version ?: $p->default_version);
        $out = ['id' => $c->id, 'provider' => ['slug' => $p->slug, 'name' => $p->name, 'category' => $p->category], 'label' => $c->label, 'environment' => $c->environment, 'api_version' => $c->api_version, 'version_status' => $version['status'] ?? null,
            'enabled' => $c->enabled, 'status' => $c->status, 'last_tested_at' => $c->last_tested_at?->toIso8601String(), 'last_test_ok' => $c->last_test_ok, 'last_test_message' => $c->last_test_message, 'last_test_ms' => $c->last_test_ms, 'consecutive_failures' => $c->consecutive_failures,
            'capabilities_detected' => $c->capabilities_detected, 'created_at' => $c->created_at?->toIso8601String()];
        if ($detail) {
            // Credentials are never returned: only which fields are set.
            $out += ['base_url' => $c->base_url, 'credentials' => collect($p->auth['fields'] ?? [])->map(fn ($f) => ['key' => $f['key'], 'label' => $f['label'], 'secret' => (bool) ($f['secret'] ?? false), 'set' => trim((string) ($c->credentials[$f['key']] ?? '')) !== ''])->all(),
                'credentials_updated_at' => $c->credentials_updated_at?->toIso8601String(), 'inbound_url' => rtrim((string) config('app.url'), '/').'/api/v1/integrations/inbound/'.$c->webhook_token, 'can_enable_production' => $c->last_test_ok === true && $c->last_tested_at !== null && $c->credentials_updated_at !== null && $c->last_tested_at->gte($c->credentials_updated_at)];
        }

        return $out;
    }
}
