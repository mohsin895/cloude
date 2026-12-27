<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Http\Controllers\Admin;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Integrations\Models\WebhookDelivery;
use App\Modules\Integrations\Models\WebhookEndpoint;
use App\Modules\Integrations\Services\WebhookEndpointService;
use App\Modules\Integrations\Services\WebhookEvents;
use App\Modules\Portal\Services\ListQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/** Staff view of webhooks: platform endpoints (all organisations' events), the event catalogue, the retry queue, and inbound receivers. */
final class WebhookAdminController
{
    public function __construct(private readonly WebhookEndpointService $service) {}

    public function events(): JsonResponse
    {
        return ApiResponse::ok(collect(WebhookEvents::all())->map(fn ($d, $t) => ['type' => $t, 'description' => $d])->values()->all());
    }

    public function endpoints(): JsonResponse
    {
        return ApiResponse::ok(WebhookEndpoint::query()->whereNull('organization_id')->orderBy('created_at')->get()->map(fn ($e) => $this->present($e))->all());
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate(['url' => ['required', 'string', 'max:500'], 'description' => ['nullable', 'string', 'max:200'], 'events' => ['required', 'array', 'min:1', 'max:60'], 'events.*' => ['string', 'max:60']]);
        $r = $this->service->create(null, $d, $request->user());

        return ApiResponse::created($this->present($r['endpoint']) + ['secret' => $r['secret']]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $e = WebhookEndpoint::query()->whereNull('organization_id')->findOrFail($id);
        $d = $request->validate(['url' => ['sometimes', 'string', 'max:500'], 'description' => ['sometimes', 'nullable', 'string', 'max:200'], 'events' => ['sometimes', 'array', 'min:1', 'max:60'], 'events.*' => ['string', 'max:60'], 'enabled' => ['sometimes', 'boolean']]);

        return ApiResponse::ok($this->present($this->service->update($e, $d)));
    }

    public function rotate(string $id): JsonResponse
    {
        $e = WebhookEndpoint::query()->whereNull('organization_id')->findOrFail($id);

        return ApiResponse::ok(['secret' => $this->service->rotateSecret($e)]);
    }

    public function test(string $id): JsonResponse
    {
        $d = $this->service->sendTest(WebhookEndpoint::query()->whereNull('organization_id')->findOrFail($id));

        return ApiResponse::ok($this->delivery($d));
    }

    public function destroy(string $id): JsonResponse
    {
        WebhookEndpoint::query()->whereNull('organization_id')->findOrFail($id)->delete();

        return ApiResponse::noContent();
    }

    /** Every delivery that still needs attention, across platform and customer endpoints. No payloads, no secrets. */
    public function queue(Request $request): JsonResponse
    {
        $status = array_values(array_intersect(explode(',', (string) $request->query('status', 'pending,retrying,failed')), ['pending', 'retrying', 'failed', 'abandoned', 'delivered']));
        $q = DB::table('webhook_deliveries as d')->join('webhook_endpoints as e', 'e.id', '=', 'd.endpoint_id')->leftJoin('organizations as o', 'o.id', '=', 'e.organization_id')
            ->whereIn('d.status', $status ?: ['failed'])->when($request->query('endpoint'), fn ($w, $v) => $w->where('d.endpoint_id', $v))->orderByDesc('d.updated_at')
            ->select('d.*', 'e.url as endpoint_url', 'e.organization_id', 'o.name as organization');
        $page = $q->paginate(ListQuery::perPage($request));
        $counts = DB::table('webhook_deliveries')->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status');

        return ApiResponse::ok(collect($page->items())->map(fn ($d) => ['id' => $d->id, 'event_type' => $d->event_type, 'event_id' => $d->event_id, 'status' => $d->status, 'attempts' => (int) $d->attempts, 'next_attempt_at' => $d->next_attempt_at,
            'last_status_code' => $d->last_status_code, 'last_error' => $d->last_error, 'host' => parse_url((string) $d->endpoint_url, PHP_URL_HOST), 'endpoint_id' => $d->endpoint_id, 'organization' => $d->organization ?? 'Platform', 'updated_at' => (string) $d->updated_at])->all(),
            ['pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()], 'counts' => $counts]);
    }

    public function retry(string $id): JsonResponse
    {
        return ApiResponse::ok($this->delivery($this->service->retry(WebhookDelivery::query()->findOrFail($id))));
    }

    public function abandon(string $id): JsonResponse
    {
        $d = WebhookDelivery::query()->findOrFail($id);
        if (! in_array($d->status, ['pending', 'retrying', 'failed'], true)) {
            throw ApiException::make('webhook.not_abandonable', 'Only an unfinished or failed delivery can be abandoned.', 409);
        }
        $d->forceFill(['status' => 'abandoned', 'next_attempt_at' => null])->save();

        return ApiResponse::ok($this->delivery($d));
    }

    /** Inbound receivers: the generic one per connection, plus the native ones modules already expose. */
    public function inbound(): JsonResponse
    {
        $native = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'api/v1/') && in_array('POST', $r->methods(), true) && preg_match('#(^|/)(webhooks|payments/notifications)/#', $r->uri()) === 1 && ! str_contains($r->uri(), 'staff/') && ! str_contains($r->uri(), 'organizations/'))
            ->map(fn ($r) => ['path' => '/'.preg_replace('#\{secret\}#', '{secret}', $r->uri()), 'name' => $r->getName()])->values()->all();

        return ApiResponse::ok(['generic' => '/api/v1/integrations/inbound/{token}', 'native' => $native]);
    }

    /** @return array<string, mixed> */
    private function present(WebhookEndpoint $e): array
    {
        return ['id' => $e->id, 'url' => $e->url, 'description' => $e->description, 'events' => $e->events, 'enabled' => $e->enabled, 'disabled_reason' => $e->disabled_reason, 'consecutive_failures' => $e->consecutive_failures,
            'last_success_at' => $e->last_success_at?->toIso8601String(), 'last_failure_at' => $e->last_failure_at?->toIso8601String(), 'created_at' => $e->created_at?->toIso8601String()];
    }

    /** @return array<string, mixed> */
    private function delivery(WebhookDelivery $d): array
    {
        return ['id' => $d->id, 'event_type' => $d->event_type, 'status' => $d->status, 'attempts' => $d->attempts, 'last_status_code' => $d->last_status_code, 'last_error' => $d->last_error, 'next_attempt_at' => $d->next_attempt_at?->toIso8601String()];
    }
}
