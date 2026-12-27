<?php

declare(strict_types=1);

namespace App\Modules\Management\Http\Controllers\Admin;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Companies\Models\Organization;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Management\Models\ApprovalPolicy;
use App\Modules\Management\Models\ApprovalRequest;
use App\Modules\Management\Models\ResellerAccount;
use App\Modules\Management\Services\ApprovalWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Approval requests: list, raise (for the whitelisted actions), approve/reject (a different person) and withdraw. */
final class ApprovalController
{
    public function __construct(private readonly ApprovalWorkflow $workflow) {}

    public function index(Request $request): JsonResponse
    {
        /** @var StaffUser $staff */
        $staff = $request->user();
        $q = ApprovalRequest::query()->latest()
            ->when($request->query('status'), fn ($w, $s) => $w->whereIn('status', explode(',', (string) $s)))
            ->when($request->query('mine'), fn ($w) => $w->where('requested_by', $staff->id));
        $page = $q->paginate(min(100, (int) $request->query('per_page', '25')));
        $names = DB::table('staff_users')->whereIn('id', collect($page->items())->flatMap(fn ($r) => [$r->requested_by, $r->decided_by])->filter()->unique())->pluck('name', 'id');
        $perms = ApprovalPolicy::query()->pluck('approver_permission', 'action');

        return ApiResponse::ok(collect($page->items())->map(fn (ApprovalRequest $r) => ['id' => $r->id, 'action' => $r->action, 'status' => $r->status, 'summary' => $r->summary, 'amount' => $r->amount, 'currency' => $r->currency,
            'organization_id' => $r->organization_id, 'requested_by' => $names[$r->requested_by] ?? null, 'decided_by' => $names[$r->decided_by] ?? null, 'decision_note' => $r->decision_note, 'error' => $r->error,
            'created_at' => $r->created_at?->toIso8601String(), 'decided_at' => $r->decided_at?->toIso8601String(), 'expires_at' => $r->expires_at->toIso8601String(), 'result' => $r->result,
            'can_decide' => $r->status === 'pending' && $r->requested_by !== $staff->id && $r->expires_at->isFuture() && isset($perms[$r->action]) && $staff->hasPermission($perms[$r->action]),
            'can_cancel' => $r->status === 'pending' && $r->requested_by === $staff->id])->all(),
            ['pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]]);
    }

    /** Raise a request. The requester needs the permission the action normally needs; the approver is someone else. */
    public function store(Request $request): JsonResponse
    {
        /** @var StaffUser $staff */
        $staff = $request->user();
        $action = (string) $request->validate(['action' => ['required', Rule::in(['wallet.credit', 'reseller.apply_discount'])]])['action'];
        $need = ['wallet.credit' => 'wallets.adjust', 'reseller.apply_discount' => 'resellers.manage'][$action];
        if (! $staff->hasPermission($need)) {
            throw ApiException::make('auth.permission_denied', "Missing permission: {$need}.", 403);
        }
        $req = match ($action) {
            'wallet.credit' => $this->walletCredit($request, $staff),
            default => $this->resellerDiscount($request, $staff),
        };

        return ApiResponse::created(['id' => $req->id, 'status' => $req->status]);
    }

    public function decide(Request $request, string $approval): JsonResponse
    {
        $d = $request->validate(['approve' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:500', 'required_if:approve,false']]);
        /** @var StaffUser $staff */
        $staff = $request->user();
        $r = $this->workflow->decide($approval, $staff, (bool) $d['approve'], $d['note'] ?? null);

        return ApiResponse::ok(['id' => $r->id, 'status' => $r->status, 'error' => $r->error, 'result' => $r->result]);
    }

    public function cancel(Request $request, string $approval): JsonResponse
    {
        /** @var StaffUser $staff */
        $staff = $request->user();

        return ApiResponse::ok(['id' => $approval, 'status' => $this->workflow->cancel($approval, $staff)->status]);
    }

    private function walletCredit(Request $request, StaffUser $staff): ApprovalRequest
    {
        $d = $request->validate(['organization_id' => ['required', 'string', 'size:26', 'exists:organizations,id'], 'currency' => ['required', Rule::in((array) config('nelsis.money.enabled_currencies'))],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:1000000000'], 'reason' => ['required', 'string', 'min:5', 'max:500']]);
        $org = Organization::query()->findOrFail($d['organization_id']);

        return $this->workflow->request('wallet.credit', $d, "Grant {$d['amount_minor']} (minor units) {$d['currency']} credit to {$org->name}: {$d['reason']}", $staff, $org->id, (int) $d['amount_minor'], $d['currency']);
    }

    private function resellerDiscount(Request $request, StaffUser $staff): ApprovalRequest
    {
        $d = $request->validate(['reseller_account_id' => ['required', 'string', 'size:26', 'exists:reseller_accounts,id']]);
        $r = ResellerAccount::query()->findOrFail($d['reseller_account_id']);

        return $this->workflow->request('reseller.apply_discount', $d, "Apply {$r->discount_percent}% reseller discount to contract prices", $staff, $r->organization_id, null, null, 'reseller_accounts', $r->id);
    }
}
