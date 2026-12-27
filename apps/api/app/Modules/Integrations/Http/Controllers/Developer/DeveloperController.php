<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Http\Controllers\Developer;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Companies\Services\OrganizationAccess;
use App\Modules\Companies\Services\OrganizationContext;
use App\Modules\Identity\Models\User;
use App\Modules\Integrations\Models\ApiRequestLog;
use App\Modules\Integrations\Models\OauthClient;
use App\Modules\Integrations\Models\WebhookDelivery;
use App\Modules\Integrations\Models\WebhookEndpoint;
use App\Modules\Integrations\Services\DeveloperCatalog;
use App\Modules\Integrations\Services\OAuthService;
use App\Modules\Integrations\Services\WebhookEndpointService;
use App\Modules\Management\Services\SettingsRegistry;
use App\Modules\Portal\Services\ListQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The developer portal for an organisation: documentation, OAuth applications, webhook endpoints, usage and request logs.
 * Reading needs api_tokens.manage as well as being a member, because logs show other keys' activity. Everything is scoped
 * to the organisation in the URL, and only interactive sessions may change anything (API keys cannot mint more access).
 */
final class DeveloperController
{
    public function __construct(private readonly OAuthService $oauth, private readonly WebhookEndpointService $webhooks) {}

    public function catalog(Request $request): JsonResponse
    {
        OrganizationContext::of($request);

        return ApiResponse::ok(DeveloperCatalog::all());
    }

    public function overview(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $org = $ctx->organization->id;
        $since = now()->subDay();
        $logs = ApiRequestLog::query()->where('organization_id', $org)->where('created_at', '>=', $since);
        $total = (clone $logs)->count();

        return ApiResponse::ok([
            'keys' => ['live' => DB::table('personal_access_tokens')->where('organization_id', $org)->where('kind', 'api')->where('environment', 'live')->count(), 'sandbox' => DB::table('personal_access_tokens')->where('organization_id', $org)->where('kind', 'api')->where('environment', 'sandbox')->count()],
            'oauth_apps' => OauthClient::query()->where('organization_id', $org)->whereNull('revoked_at')->count(),
            'webhook_endpoints' => WebhookEndpoint::query()->where('organization_id', $org)->count(),
            'requests_24h' => $total, 'errors_24h' => (clone $logs)->where('status', '>=', 500)->count(), 'rate_limited_24h' => (clone $logs)->where('status', 429)->count(),
            'sandbox_enabled' => (bool) SettingsRegistry::get('integrations', 'sandbox_enabled'), 'oauth_enabled' => (bool) SettingsRegistry::get('integrations', 'oauth_enabled'),
            'default_rate_limit' => SettingsRegistry::int('integrations', 'api_default_rate_limit'),
        ]);
    }

    // OAuth applications

    public function clients(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);

        return ApiResponse::ok(OauthClient::query()->where('organization_id', $ctx->organization->id)->orderByDesc('created_at')->get()->map(fn ($c) => $this->client($c))->all());
    }

    public function clientStore(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request, true);
        $d = $request->validate([
            'name' => ['required', 'string', 'max:100'], 'description' => ['nullable', 'string', 'max:300'], 'redirect_uris' => ['required', 'array', 'min:1', 'max:5'], 'redirect_uris.*' => ['string', 'max:500'],
            'scopes' => ['required', 'array', 'min:1', 'max:16'], 'scopes.*' => ['string'], 'confidential' => ['sometimes', 'boolean'],
        ]);
        $this->checkScopes($d['scopes'], $ctx);
        if (OauthClient::query()->where('organization_id', $ctx->organization->id)->whereNull('revoked_at')->count() >= 10) {
            throw ApiException::make('oauth.too_many_clients', 'An organisation can have at most 10 active applications.', 409);
        }
        /** @var User $user */
        $user = $request->user();
        $r = $this->oauth->createClient($ctx->organization->id, $user->id, $d['name'], $d['description'] ?? null, $d['redirect_uris'], $d['scopes'], (bool) ($d['confidential'] ?? true));

        return ApiResponse::created($this->client($r['client']) + ['client_secret' => $r['secret']]);
    }

    public function clientRevoke(Request $request, string $organization, string $client): JsonResponse
    {
        $ctx = $this->ctx($request, true);
        $this->oauth->revokeClient(OauthClient::query()->where('organization_id', $ctx->organization->id)->findOrFail($client));

        return ApiResponse::noContent();
    }

    /** What the consent page shows: only the application's public details. */
    public function authorizeInfo(Request $request, string $organization, string $clientId): JsonResponse
    {
        $ctx = $this->ctx($request, true);
        $c = OauthClient::query()->where('organization_id', $ctx->organization->id)->whereNull('revoked_at')->where('client_id', $clientId)->first()
            ?? throw ApiException::make('oauth.client_invalid', 'Unknown application.', 404);
        $labels = OrganizationAccess::PERMISSIONS;

        return ApiResponse::ok(['name' => $c->name, 'description' => $c->description, 'organization' => $ctx->organization->name, 'redirect_uris' => $c->redirect_uris,
            'scopes' => array_map(fn ($s) => ['scope' => $s, 'description' => $labels[$s] ?? $s, 'held' => $ctx->can($s)], $c->scopes)]);
    }

    /** The signed-in member approves an application. Returns where to send the browser; the code never passes through Claude or logs. */
    public function authorizeApprove(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request, true);
        $d = $request->validate(['client_id' => ['required', 'string', 'max:60'], 'redirect_uri' => ['required', 'string', 'max:500'], 'scopes' => ['required', 'array', 'min:1'], 'scopes.*' => ['string'],
            'code_challenge' => ['required', 'string', 'max:128'], 'code_challenge_method' => ['required', 'in:S256'], 'state' => ['nullable', 'string', 'max:200']]);
        $c = OauthClient::query()->where('client_id', $d['client_id'])->first() ?? throw ApiException::make('oauth.client_invalid', 'Unknown application.', 404);
        /** @var User $user */
        $user = $request->user();
        $to = $this->oauth->authorize($c, $user, $ctx->organization->id, $d['scopes'], $d['redirect_uri'], $d['code_challenge'], $d['code_challenge_method'], $d['state'] ?? null, $ctx->permissions);

        return ApiResponse::ok(['redirect_to' => $to]);
    }

    // Webhooks

    public function endpoints(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);

        return ApiResponse::ok(WebhookEndpoint::query()->where('organization_id', $ctx->organization->id)->orderBy('created_at')->get()->map(fn ($e) => $this->endpoint($e))->all());
    }

    public function endpointStore(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request, true);
        $d = $request->validate(['url' => ['required', 'string', 'max:500'], 'description' => ['nullable', 'string', 'max:200'], 'events' => ['required', 'array', 'min:1', 'max:60'], 'events.*' => ['string', 'max:60']]);
        $r = $this->webhooks->create($ctx->organization->id, $d, $request->user());

        return ApiResponse::created($this->endpoint($r['endpoint']) + ['secret' => $r['secret']]);
    }

    public function endpointUpdate(Request $request, string $organization, string $endpoint): JsonResponse
    {
        $e = $this->own($request, $endpoint, true);
        $d = $request->validate(['url' => ['sometimes', 'string', 'max:500'], 'description' => ['sometimes', 'nullable', 'string', 'max:200'], 'events' => ['sometimes', 'array', 'min:1', 'max:60'], 'events.*' => ['string', 'max:60'], 'enabled' => ['sometimes', 'boolean']]);

        return ApiResponse::ok($this->endpoint($this->webhooks->update($e, $d)));
    }

    public function endpointRotate(Request $request, string $organization, string $endpoint): JsonResponse
    {
        return ApiResponse::ok(['secret' => $this->webhooks->rotateSecret($this->own($request, $endpoint, true))]);
    }

    public function endpointTest(Request $request, string $organization, string $endpoint): JsonResponse
    {
        $d = $this->webhooks->sendTest($this->own($request, $endpoint, true));

        return ApiResponse::ok($this->delivery($d));
    }

    public function endpointDestroy(Request $request, string $organization, string $endpoint): JsonResponse
    {
        $this->own($request, $endpoint, true)->delete();

        return ApiResponse::noContent();
    }

    public function deliveries(Request $request, string $organization, string $endpoint): JsonResponse
    {
        $e = $this->own($request, $endpoint, false);
        $page = WebhookDelivery::query()->where('endpoint_id', $e->id)->orderByDesc('created_at')->paginate(ListQuery::perPage($request));

        return ApiResponse::ok(collect($page->items())->map(fn ($d) => $this->delivery($d))->all(), ['pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]]);
    }

    public function deliveryRetry(Request $request, string $organization, string $delivery): JsonResponse
    {
        $ctx = $this->ctx($request, true);
        $d = WebhookDelivery::query()->with('endpoint')->findOrFail($delivery);
        if ($d->endpoint->organization_id !== $ctx->organization->id) {
            throw ApiException::make('webhook.not_found', 'Delivery not found.', 404);
        }

        return ApiResponse::ok($this->delivery($this->webhooks->retry($d)));
    }

    // Usage and logs

    public function usage(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $days = min(90, max(1, (int) $request->query('days', 14)));
        $q = fn () => DB::table('api_request_logs')->where('organization_id', $ctx->organization->id)->where('created_at', '>=', now()->subDays($days)->startOfDay());
        $daily = $q()->selectRaw("to_char(date_trunc('day', created_at), 'YYYY-MM-DD') as day, count(*) as requests, count(*) filter (where status >= 500) as errors, count(*) filter (where status >= 400 and status < 500) as client_errors, count(*) filter (where status = 429) as rate_limited, round(avg(duration_ms)) as avg_ms")->groupBy('day')->orderBy('day')->get();
        $routes = $q()->selectRaw('method, route, count(*) as requests, count(*) filter (where status >= 400) as errors, round(avg(duration_ms)) as avg_ms')->groupBy('method', 'route')->orderByDesc('requests')->limit(10)->get();
        $keys = $q()->selectRaw('token_id, kind, environment, count(*) as requests, max(created_at) as last_used')->groupBy('token_id', 'kind', 'environment')->orderByDesc('requests')->limit(10)->get();
        $names = DB::table('personal_access_tokens')->whereIn('id', $keys->pluck('token_id'))->pluck('name', 'id');

        return ApiResponse::ok([
            'days' => $days, 'total' => (int) $daily->sum('requests'), 'errors' => (int) $daily->sum('errors'), 'rate_limited' => (int) $daily->sum('rate_limited'),
            'daily' => $daily->map(fn ($r) => ['day' => $r->day, 'requests' => (int) $r->requests, 'errors' => (int) $r->errors, 'client_errors' => (int) $r->client_errors, 'rate_limited' => (int) $r->rate_limited, 'avg_ms' => (int) $r->avg_ms])->all(),
            'top_routes' => $routes->map(fn ($r) => ['method' => $r->method, 'route' => $r->route, 'requests' => (int) $r->requests, 'errors' => (int) $r->errors, 'avg_ms' => (int) $r->avg_ms])->all(),
            'keys' => $keys->map(fn ($r) => ['name' => $names[$r->token_id] ?? '(deleted key)', 'kind' => $r->kind, 'environment' => $r->environment, 'requests' => (int) $r->requests, 'last_used' => $r->last_used])->all(),
        ]);
    }

    public function logs(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $d = $request->validate(['status' => ['nullable', 'regex:/^[1-5]xx$|^\d{3}$/'], 'method' => ['nullable', 'in:GET,POST,PATCH,PUT,DELETE'], 'token' => ['nullable', 'integer'], 'environment' => ['nullable', 'in:live,sandbox'], 'search' => ['nullable', 'string', 'max:100']]);
        $q = ApiRequestLog::query()->where('organization_id', $ctx->organization->id)->orderByDesc('created_at')->orderByDesc('id')
            ->when($d['method'] ?? null, fn ($w, $v) => $w->where('method', $v))->when($d['token'] ?? null, fn ($w, $v) => $w->where('token_id', $v))->when($d['environment'] ?? null, fn ($w, $v) => $w->where('environment', $v))
            ->when($d['search'] ?? null, fn ($w, $v) => $w->where('route', 'ilike', '%'.ListQuery::like($v).'%'))
            ->when($d['status'] ?? null, fn ($w, $v) => str_ends_with($v, 'xx') ? $w->whereBetween('status', [(int) $v[0] * 100, (int) $v[0] * 100 + 99]) : $w->where('status', (int) $v));
        $page = $q->paginate(ListQuery::perPage($request));

        return ApiResponse::ok(collect($page->items())->map(fn ($l) => ['id' => $l->id, 'time' => $l->created_at?->toIso8601String(), 'method' => $l->method, 'route' => $l->route, 'status' => $l->status, 'duration_ms' => $l->duration_ms, 'ip' => $l->ip,
            'user_agent' => $l->user_agent, 'kind' => $l->kind, 'environment' => $l->environment, 'error_code' => $l->error_code, 'token_id' => $l->token_id])->all(),
            ['pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]]);
    }

    private function ctx(Request $request, bool $write = false): OrganizationContext
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('api_tokens.manage');
        if ($write && ! $request->user()?->currentAccessToken()?->can('session')) {
            throw ApiException::make('developer.session_required', 'This can only be changed from a signed-in session, not with an API key.', 403);
        }

        return $ctx;
    }

    private function own(Request $request, string $id, bool $write): WebhookEndpoint
    {
        $ctx = $this->ctx($request, $write);

        return WebhookEndpoint::query()->where('organization_id', $ctx->organization->id)->find($id) ?? throw ApiException::make('webhook.not_found', 'Endpoint not found.', 404);
    }

    /** @param list<string> $scopes */
    private function checkScopes(array $scopes, OrganizationContext $ctx): void
    {
        $bad = array_diff($scopes, array_diff($ctx->permissions, OAuthService::FORBIDDEN));
        if ($bad !== []) {
            throw ApiException::make('organization.scope_not_allowed', 'You cannot grant: '.implode(', ', $bad).'.', 403, ['scopes' => array_values($bad)]);
        }
    }

    /** @return array<string, mixed> */
    private function client(OauthClient $c): array
    {
        return ['id' => $c->id, 'name' => $c->name, 'description' => $c->description, 'client_id' => $c->client_id, 'confidential' => $c->secret_hash !== null, 'redirect_uris' => $c->redirect_uris, 'scopes' => $c->scopes,
            'revoked' => $c->revoked_at !== null, 'created_at' => $c->created_at?->toIso8601String(),
            'active_tokens' => DB::table('personal_access_tokens')->where('oauth_client_id', $c->id)->count()];
    }

    /** @return array<string, mixed> */
    private function endpoint(WebhookEndpoint $e): array
    {
        return ['id' => $e->id, 'url' => $e->url, 'description' => $e->description, 'events' => $e->events, 'enabled' => $e->enabled, 'disabled_reason' => $e->disabled_reason, 'consecutive_failures' => $e->consecutive_failures,
            'last_success_at' => $e->last_success_at?->toIso8601String(), 'last_failure_at' => $e->last_failure_at?->toIso8601String(), 'created_at' => $e->created_at?->toIso8601String()];
    }

    /** @return array<string, mixed> */
    private function delivery(WebhookDelivery $d): array
    {
        return ['id' => $d->id, 'event_type' => $d->event_type, 'event_id' => $d->event_id, 'status' => $d->status, 'attempts' => $d->attempts, 'last_status_code' => $d->last_status_code, 'last_error' => $d->last_error,
            'last_duration_ms' => $d->last_duration_ms, 'next_attempt_at' => $d->next_attempt_at?->toIso8601String(), 'delivered_at' => $d->delivered_at?->toIso8601String(), 'created_at' => $d->created_at?->toIso8601String()];
    }
}
