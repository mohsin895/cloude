<?php

declare(strict_types=1);

namespace App\Modules\Management\Http\Controllers;

use App\Core\Http\ApiResponse;
use App\Modules\Companies\Services\OrganizationContext;
use App\Modules\Management\Models\Quotation;
use App\Modules\Management\Services\QuotationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The customer's view of quotations sent to their organisation: read, accept or decline. Drafts and internal notes never appear. */
final class PortalQuotationController
{
    public function __construct(private readonly QuotationService $service) {}

    public function index(Request $request, string $organization): JsonResponse
    {
        OrganizationContext::of($request)->authorize('billing.view');
        $org = OrganizationContext::of($request)->organization;

        return ApiResponse::ok(Quotation::query()->where('organization_id', $org->id)->whereIn('status', ['sent', 'accepted', 'declined', 'expired', 'invoiced'])->latest('sent_at')->get()
            ->map(fn (Quotation $q) => $this->present($q, false))->all());
    }

    public function show(Request $request, string $organization, string $quotation): JsonResponse
    {
        OrganizationContext::of($request)->authorize('billing.view');

        return ApiResponse::ok($this->present($this->find($request, $quotation), true));
    }

    public function respond(Request $request, string $organization, string $quotation): JsonResponse
    {
        OrganizationContext::of($request)->authorize('billing.manage');
        $d = $request->validate(['accept' => ['required', 'boolean']]);
        $q = $this->service->respond($this->find($request, $quotation), (bool) $d['accept']);

        return ApiResponse::ok($this->present($q, true));
    }

    private function find(Request $request, string $id): Quotation
    {
        return Quotation::query()->where('organization_id', OrganizationContext::of($request)->organization->id)->whereIn('status', ['sent', 'accepted', 'declined', 'expired', 'invoiced'])->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function present(Quotation $q, bool $withLines): array
    {
        $out = ['id' => $q->id, 'number' => $q->number, 'title' => $q->title, 'status' => $q->status, 'currency' => $q->currency, 'total' => (string) $q->total, 'valid_until' => $q->valid_until?->toDateString(), 'sent_at' => $q->sent_at?->toIso8601String()];
        if ($withLines) {
            $out += ['terms' => $q->terms, 'subtotal' => (string) $q->subtotal, 'discount_total' => (string) $q->discount_total, 'can_respond' => $q->status === 'sent',
                'lines' => $q->lines()->orderBy('sort')->get()->map(fn ($l) => ['description' => $l->description, 'quantity' => (string) $l->quantity, 'unit_amount' => (string) $l->unit_amount, 'discount_percent' => (string) $l->discount_percent, 'line_total' => (string) $l->line_total])->all()];
        }

        return $out;
    }
}
