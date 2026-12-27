<?php

declare(strict_types=1);

namespace App\Modules\Management\Http\Controllers\Admin;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Management\Models\ResellerAccount;
use App\Modules\Management\Models\ResellerCustomer;
use App\Modules\Management\Services\ApprovalWorkflow;
use App\Modules\Management\Services\ResellerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Reseller management: accounts, tiers, the customers each reseller manages, and applying the tier discount as contract prices. */
final class ResellerController
{
    public function __construct(private readonly ResellerService $service, private readonly ApprovalWorkflow $workflow) {}

    public function index(): JsonResponse
    {
        $rows = DB::table('reseller_accounts as r')->join('organizations as o', 'o.id', '=', 'r.organization_id')
            ->selectRaw('r.*, o.name as organization, (select count(*) from reseller_customers c where c.reseller_account_id = r.id) as customers,
                (select count(*) from organization_price_overrides p where p.organization_id = r.organization_id and p.note = ?) as tier_prices', [ResellerService::NOTE])->orderBy('o.name')->get();

        return ApiResponse::ok(['resellers' => $rows, 'approval_required' => $this->workflow->requires('reseller.apply_discount')]);
    }

    public function show(string $reseller): JsonResponse
    {
        $r = ResellerAccount::query()->findOrFail($reseller);

        return ApiResponse::ok(['reseller' => $r, 'organization' => DB::table('organizations')->where('id', $r->organization_id)->first(['id', 'name']),
            'customers' => DB::table('reseller_customers as c')->join('organizations as o', 'o.id', '=', 'c.organization_id')->where('c.reseller_account_id', $r->id)
                ->selectRaw("o.id, o.name, o.status, (select count(*) from services s where s.organization_id = o.id and s.status in ('active','suspended')) as live_services")->orderBy('o.name')->get(),
            'approval_required' => $this->workflow->requires('reseller.apply_discount')]);
    }

    public function store(Request $request): JsonResponse
    {
        $d = $this->validated($request, true);
        $r = ResellerAccount::query()->create($d + ['status' => 'pending']);

        return ApiResponse::created($r->toArray());
    }

    public function update(Request $request, string $reseller): JsonResponse
    {
        $r = ResellerAccount::query()->findOrFail($reseller);
        $d = $this->validated($request, false);
        $changedDiscount = isset($d['discount_percent']) && (float) $d['discount_percent'] !== (float) $r->discount_percent;
        $r->fill($d)->save();

        return ApiResponse::ok(['reseller' => $r->refresh(), 'discount_changed' => $changedDiscount, 'note' => $changedDiscount ? 'The new percentage applies to contract prices only after you apply the discount.' : null]);
    }

    public function attach(Request $request, string $reseller): JsonResponse
    {
        $r = ResellerAccount::query()->findOrFail($reseller);
        $d = $request->validate(['organization_id' => ['required', 'string', 'size:26', 'exists:organizations,id']]);
        if ($d['organization_id'] === $r->organization_id) {
            throw ApiException::make('reseller.self', 'A reseller cannot be its own customer.', 422);
        }
        if (ResellerCustomer::query()->where('organization_id', $d['organization_id'])->exists()) {
            throw ApiException::make('reseller.already_managed', 'That organisation already belongs to a reseller.', 409);
        }
        ResellerCustomer::query()->create(['reseller_account_id' => $r->id, 'organization_id' => $d['organization_id']]);

        return $this->show($reseller);
    }

    public function detach(string $reseller, string $organization): JsonResponse
    {
        ResellerCustomer::query()->where(['reseller_account_id' => $reseller, 'organization_id' => $organization])->firstOrFail()->delete();

        return $this->show($reseller);
    }

    /** Applies the discount directly when no approval is configured; otherwise tells the caller to raise an approval request. */
    public function applyDiscount(Request $request, string $reseller): JsonResponse
    {
        if ($this->workflow->requires('reseller.apply_discount')) {
            throw ApiException::make('approval.required', 'Applying a reseller discount needs a second person’s approval. Raise an approval request.', 409, ['action' => 'reseller.apply_discount']);
        }
        /** @var StaffUser $staff */
        $staff = $request->user();

        return ApiResponse::ok($this->service->applyDiscount(ResellerAccount::query()->findOrFail($reseller), $staff));
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $create): array
    {
        return $request->validate(['organization_id' => [$create ? 'required' : 'prohibited', 'string', 'size:26', 'exists:organizations,id', Rule::unique('reseller_accounts', 'organization_id')],
            'tier' => [$create ? 'required' : 'sometimes', Rule::in(['standard', 'silver', 'gold', 'platinum'])], 'status' => [$create ? 'prohibited' : 'sometimes', Rule::in(['pending', 'active', 'suspended'])],
            'discount_percent' => [$create ? 'required' : 'sometimes', 'numeric', 'min:0', 'max:60'], 'notes' => ['nullable', 'string', 'max:2000']]);
    }
}
