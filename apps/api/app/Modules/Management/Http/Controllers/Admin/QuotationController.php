<?php

declare(strict_types=1);

namespace App\Modules\Management\Http\Controllers\Admin;

use App\Core\Http\ApiResponse;
use App\Modules\Companies\Models\Organization;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Management\Models\Quotation;
use App\Modules\Management\Services\ApprovalWorkflow;
use App\Modules\Management\Services\QuotationService;
use App\Modules\Portal\Services\ListQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Staff side of custom quotations. */
final class QuotationController
{
    public function __construct(private readonly QuotationService $service, private readonly ApprovalWorkflow $workflow) {}

    public function index(Request $request): JsonResponse
    {
        $q = DB::table('quotations as q')->join('organizations as o', 'o.id', '=', 'q.organization_id')
            ->when($request->query('status'), fn ($w, $s) => $w->whereIn('q.status', explode(',', (string) $s)))
            ->when(trim((string) $request->query('q')), fn ($w, $t) => $w->where(fn ($x) => $x->where('q.number', 'ilike', ListQuery::like($t))->orWhere('o.name', 'ilike', ListQuery::like($t))->orWhere('q.title', 'ilike', ListQuery::like($t))))
            ->select('q.id', 'q.number', 'q.title', 'q.status', 'q.currency', 'q.total', 'q.valid_until', 'q.sent_at', 'q.created_at', 'o.name as organization', 'o.id as organization_id');
        ListQuery::sort($q, $request, ['created_at' => 'q.created_at', 'total' => 'q.total', 'status' => 'q.status', 'valid_until' => 'q.valid_until'], '-created_at');
        $page = $q->paginate(ListQuery::perPage($request));

        return ApiResponse::ok($page->items(), ['pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]]);
    }

    public function show(string $quotation): JsonResponse
    {
        $q = Quotation::query()->with('lines')->findOrFail($quotation);

        return ApiResponse::ok($this->present($q));
    }

    public function store(Request $request): JsonResponse
    {
        $d = $this->validated($request, true);
        $org = Organization::query()->findOrFail($d['organization_id']);
        /** @var StaffUser $staff */
        $staff = $request->user();
        $q = $this->service->create($org, $d, $d['lines'], $staff);

        return ApiResponse::created($this->present($q->load('lines')));
    }

    public function update(Request $request, string $quotation): JsonResponse
    {
        $d = $this->validated($request, false);
        $q = $this->service->update(Quotation::query()->findOrFail($quotation), $d, $d['lines'] ?? null);

        return ApiResponse::ok($this->present($q->load('lines')));
    }

    public function submit(Request $request, string $quotation): JsonResponse
    {
        /** @var StaffUser $staff */
        $staff = $request->user();

        return ApiResponse::ok($this->service->submit(Quotation::query()->findOrFail($quotation), $staff, $this->workflow));
    }

    public function invoice(Request $request, string $quotation): JsonResponse
    {
        /** @var StaffUser $staff */
        $staff = $request->user();
        $inv = $this->service->invoice(Quotation::query()->findOrFail($quotation), $staff);

        return ApiResponse::ok(['invoice_id' => $inv->id, 'number' => $inv->number, 'total' => (string) $inv->total]);
    }

    public function cancel(Request $request, string $quotation): JsonResponse
    {
        $q = Quotation::query()->findOrFail($quotation);
        abort_unless(in_array($q->status, ['draft', 'pending_approval', 'sent'], true), 409, 'This quotation can no longer be cancelled.');
        $q->forceFill(['status' => 'cancelled'])->save();

        return ApiResponse::ok(['status' => 'cancelled']);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $create): array
    {
        $cur = (array) config('nelsis.money.enabled_currencies');

        return $request->validate([
            'organization_id' => [$create ? 'required' : 'prohibited', 'string', 'size:26', 'exists:organizations,id'],
            'currency' => [$create ? 'required' : 'prohibited', Rule::in($cur)],
            'quote_request_id' => ['nullable', 'string', 'size:26', 'exists:quote_requests,id'],
            'title' => [$create ? 'required' : 'sometimes', 'string', 'min:3', 'max:200'], 'valid_until' => ['nullable', 'date', 'after:today'],
            'terms' => ['nullable', 'string', 'max:5000'], 'internal_notes' => ['nullable', 'string', 'max:5000'],
            'lines' => [$create ? 'required' : 'sometimes', 'array', 'min:1', 'max:50'], 'lines.*.description' => ['required', 'string', 'max:300'], 'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'lines.*.unit_amount' => ['required', 'numeric', 'min:0', 'max:1000000000'], 'lines.*.discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'], 'lines.*.plan_id' => ['nullable', 'string', 'size:26', 'exists:plans,id'],
        ]);
    }

    /** @return array<string, mixed> */
    private function present(Quotation $q): array
    {
        return ['id' => $q->id, 'number' => $q->number, 'organization_id' => $q->organization_id, 'title' => $q->title, 'status' => $q->status, 'currency' => $q->currency, 'valid_until' => $q->valid_until?->toDateString(),
            'terms' => $q->terms, 'internal_notes' => $q->internal_notes, 'subtotal' => (string) $q->subtotal, 'discount_total' => (string) $q->discount_total, 'total' => (string) $q->total, 'sent_at' => $q->sent_at?->toIso8601String(),
            'responded_at' => $q->responded_at?->toIso8601String(), 'approval_request_id' => $q->approval_request_id, 'invoice_id' => $q->invoice_id,
            'lines' => $q->lines->sortBy('sort')->values()->map(fn ($l) => ['description' => $l->description, 'quantity' => (string) $l->quantity, 'unit_amount' => (string) $l->unit_amount, 'discount_percent' => (string) $l->discount_percent, 'line_total' => (string) $l->line_total])->all()];
    }
}
