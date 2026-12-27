<?php

declare(strict_types=1);

namespace App\Modules\Portal\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Catalog\Models\QuoteRequest;
use App\Modules\Companies\Services\OrganizationContext;
use App\Modules\Portal\Services\ListQuery;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * An organisation's custom quote requests. Accepting a quote records the decision; the order is
 * created from it by our team (self-service checkout of quotes arrives with the ordering phase).
 */
final class QuoteController
{
    public function __construct(private readonly TimePresenter $time) {}

    public function index(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('billing.view');
        $rows = DB::table('quote_requests as q')->leftJoin('products as p', 'p.id', '=', 'q.product_id')->leftJoin('plans as pl', 'pl.id', '=', 'q.plan_id')
            ->where('q.organization_id', $ctx->organization->id)->orderByDesc('q.created_at')
            ->paginate(ListQuery::perPage($request), ['q.*', 'p.name as product', 'pl.name as plan']);

        return ApiResponse::ok($rows->through(fn ($q) => $this->row($q)), ['can_manage' => $ctx->can('billing.manage')]);
    }

    public function show(Request $request, string $organization, string $quote): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('billing.view');

        return ApiResponse::ok($this->row($this->find($ctx, $quote)) + ['can_manage' => $ctx->can('billing.manage')]);
    }

    public function decide(Request $request, string $organization, string $quote): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('billing.manage');
        $data = $request->validate(['decision' => ['required', Rule::in(['accept', 'decline', 'withdraw'])]]);
        $q = QuoteRequest::query()->findOrFail($this->find($ctx, $quote)->id);
        if ($data['decision'] === 'withdraw') {
            if (! in_array($q->status, ['new', 'reviewing'], true)) {
                throw ApiException::make('quote.not_open', 'Only a request that has not been quoted yet can be withdrawn.', 409);
            }
            $q->update(['status' => 'withdrawn', 'responded_at' => now()]);
        } else {
            if ($q->status !== 'quoted') {
                throw ApiException::make('quote.not_quoted', 'There is no quote to respond to yet.', 409);
            }
            if ($q->valid_until && $q->valid_until->isPast()) {
                $q->update(['status' => 'expired']);
                throw ApiException::make('quote.expired', 'This quote has expired. Ask us for a new one.', 409);
            }
            $q->update(['status' => $data['decision'] === 'accept' ? 'accepted' : 'declined', 'responded_at' => now()]);
        }

        return $this->show($request, $organization, $quote);
    }

    private function find(OrganizationContext $ctx, string $id): object
    {
        $q = preg_match('/^[0-9a-z]{26}$/', $id) ? DB::table('quote_requests as q')->leftJoin('products as p', 'p.id', '=', 'q.product_id')->leftJoin('plans as pl', 'pl.id', '=', 'q.plan_id')
            ->where(['q.organization_id' => $ctx->organization->id, 'q.id' => $id])->first(['q.*', 'p.name as product', 'pl.name as plan']) : null;

        return $q ?? throw ApiException::make('quote.not_found', 'Quote not found.', 404);
    }

    /** @return array<string, mixed> */
    private function row(object $q): array
    {
        $iso = fn (?string $t) => $t ? $this->time->iso(CarbonImmutable::parse($t)) : null;
        $expired = $q->status === 'quoted' && $q->valid_until && CarbonImmutable::parse($q->valid_until)->isPast();

        return [
            'id' => $q->id, 'number' => $q->number, 'status' => $expired ? 'expired' : $q->status, 'product' => $q->product, 'plan' => $q->plan,
            'requirements' => $q->requirements, 'configuration' => $q->configuration ? json_decode($q->configuration, true) : null, 'currency' => $q->currency,
            'quote' => $q->quoted_recurring !== null ? [
                'recurring_minor' => ListQuery::minor($q->quoted_recurring, $q->currency), 'setup_minor' => ListQuery::minor($q->quoted_setup ?? '0', $q->currency),
                'cycle' => $q->quoted_cycle, 'terms' => $q->quoted_terms, 'valid_until' => $iso($q->valid_until),
            ] : null,
            'created_at' => $iso($q->created_at), 'responded_at' => $iso($q->responded_at),
        ];
    }
}
