<?php

declare(strict_types=1);

namespace App\Modules\Management\Http\Controllers\Admin;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Companies\Models\Organization;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Management\Models\EnterpriseAccount;
use App\Modules\Portal\Services\ListQuery;
use App\Modules\Subscriptions\Services\SubscriptionEngine;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Customer CRM: organisations with live service/revenue figures, a 360° view, tags, notes, the multi-company hierarchy
 * (a parent organisation and its subsidiaries) and enterprise account management.
 */
final class CrmController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $q = DB::table('organizations as o')->leftJoin('users as u', 'u.id', '=', 'o.owner_id')->leftJoin('enterprise_accounts as e', 'e.organization_id', '=', 'o.id')->leftJoin('reseller_accounts as r', 'r.organization_id', '=', 'o.id')
            ->when($request->query('status'), fn ($w, $s) => $w->whereIn('o.status', explode(',', (string) $s)))
            ->when($request->query('kyc'), fn ($w, $s) => $w->whereIn('o.kyc_status', explode(',', (string) $s)))
            ->when($request->query('segment') === 'enterprise', fn ($w) => $w->whereNotNull('e.id'))
            ->when($request->query('segment') === 'reseller', fn ($w) => $w->whereNotNull('r.id'))
            ->when($request->query('segment') === 'subsidiary', fn ($w) => $w->whereNotNull('o.parent_id'))
            ->when($request->query('tag'), fn ($w, $t) => $w->whereRaw('o.tags @> ?::jsonb', [json_encode([(string) $t])]))
            ->when(trim((string) $request->query('q')), fn ($w, $t) => $w->where(fn ($x) => $x->where('o.name', 'ilike', ListQuery::like($t))->orWhere('o.billing_email', 'ilike', ListQuery::like($t))
                ->orWhereRaw('u.email::text ilike ?', [ListQuery::like($t)])->orWhere('o.tax_id', 'ilike', ListQuery::like($t))))
            ->selectRaw("o.id, o.name, o.status, o.kyc_status, o.country_code, o.default_currency, o.tags, o.parent_id, o.created_at, u.email::text as owner_email, (e.id is not null) as enterprise, (r.id is not null) as reseller,
                (select count(*) from services s where s.organization_id = o.id and s.status in ('active','suspended')) as live_services,
                (select count(*) from subscriptions b where b.organization_id = o.id and b.status in ('active','past_due')) as subscriptions,
                (select count(*) from invoices i where i.organization_id = o.id and i.status in ('unpaid','partially_paid','overdue') and i.kind != 'deposit') as open_invoices,
                (select max(t.created_at) from tickets t where t.organization_id = o.id) as last_ticket_at");
        ListQuery::sort($q, $request, ['name' => 'o.name', 'created_at' => 'o.created_at', 'status' => 'o.status', 'live_services' => DB::raw('live_services'), 'open_invoices' => DB::raw('open_invoices')], '-created_at');
        $page = $q->paginate(ListQuery::perPage($request));

        return ApiResponse::ok(collect($page->items())->map(fn ($r) => (array) $r + [])->map(function ($r) {
            $r['tags'] = json_decode((string) $r['tags'], true) ?: [];

            return $r;
        })->all(), ['pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
            'segments' => ['enterprise' => DB::table('enterprise_accounts')->count(), 'reseller' => DB::table('reseller_accounts')->count(), 'subsidiary' => DB::table('organizations')->whereNotNull('parent_id')->count()]]);
    }

    public function show(string $organization): JsonResponse
    {
        $o = Organization::query()->findOrFail($organization);
        $members = DB::table('organization_members as m')->join('users as u', 'u.id', '=', 'm.user_id')->leftJoin('roles as r', 'r.id', '=', 'm.role_id')->where('m.organization_id', $o->id)
            ->get(['u.id', 'u.name', DB::raw('u.email::text as email'), 'r.name as role', 'u.last_login_at', 'u.status']);
        $money = fn ($t) => $t;
        $mrr = DB::table('subscriptions')->where('organization_id', $o->id)->whereIn('status', ['active', 'past_due'])->where('billing_model', '!=', 'hourly_arrears')->get(['currency', 'amount', 'cycle']);
        $mrrBy = [];
        foreach ($mrr as $s) {
            $mrrBy[$s->currency] = (string) BigDecimal::of($mrrBy[$s->currency] ?? '0')->plus(BigDecimal::of((string) $s->amount)->dividedBy(SubscriptionEngine::MONTHS[$s->cycle] ?? 1, 4, RoundingMode::HalfUp));
        }
        $children = Organization::query()->where('parent_id', $o->id)->get(['id', 'name', 'status']);
        $group = $children->pluck('id')->push($o->id);

        return ApiResponse::ok($money([
            'organization' => ['id' => $o->id, 'name' => $o->name, 'legal_name' => $o->legal_name, 'status' => $o->status, 'kyc_status' => $o->kyc_status, 'country_code' => $o->country_code, 'default_currency' => $o->default_currency,
                'tax_id' => $o->tax_id, 'billing_email' => $o->billing_email, 'timezone' => $o->timezone, 'credit_limit' => DB::table('organizations')->where('id', $o->id)->value('credit_limit'), 'tags' => $o->tags ?? [], 'parent_id' => $o->parent_id, 'created_at' => $o->created_at?->toIso8601String(), 'owner_id' => $o->owner_id],
            'parent' => $o->parent_id ? DB::table('organizations')->where('id', $o->parent_id)->first(['id', 'name', 'status']) : null,
            'children' => $children,
            'members' => $members,
            'figures' => ['mrr_by_currency' => $mrrBy, 'live_services' => DB::table('services')->where('organization_id', $o->id)->whereIn('status', ['active', 'suspended'])->count(),
                'open_invoices' => DB::table('invoices')->where('organization_id', $o->id)->whereIn('status', ['unpaid', 'partially_paid', 'overdue'])->where('kind', '!=', 'deposit')->groupBy('currency')->selectRaw('currency, count(*) as n, sum(total - amount_paid - amount_credited)::text as open')->get(),
                'wallets' => DB::table('wallets')->where('organization_id', $o->id)->get(['currency', 'balance', 'status']), 'orders' => DB::table('orders')->where('organization_id', $o->id)->count(),
                'open_tickets' => DB::table('tickets')->where('organization_id', $o->id)->whereNotIn('status', ['resolved', 'closed'])->count(), 'lifetime_paid' => DB::table('payments')->where('organization_id', $o->id)->whereIn('status', ['succeeded', 'partially_refunded', 'refunded'])->groupBy('currency')->selectRaw('currency, sum(amount)::text as amount')->pluck('amount', 'currency')],
            'group' => ['organizations' => $group->count(), 'live_services' => DB::table('services')->whereIn('organization_id', $group)->whereIn('status', ['active', 'suspended'])->count(),
                'open_invoices' => DB::table('invoices')->whereIn('organization_id', $group)->whereIn('status', ['unpaid', 'partially_paid', 'overdue'])->where('kind', '!=', 'deposit')->groupBy('currency')->selectRaw('currency, count(*) as n, sum(total - amount_paid - amount_credited)::text as open')->get()],
            'enterprise' => EnterpriseAccount::query()->where('organization_id', $o->id)->first(),
            'reseller' => DB::table('reseller_accounts')->where('organization_id', $o->id)->first(['id', 'tier', 'status', 'discount_percent']),
            'reseller_parent' => DB::table('reseller_customers as c')->join('reseller_accounts as r', 'r.id', '=', 'c.reseller_account_id')->join('organizations as ro', 'ro.id', '=', 'r.organization_id')->where('c.organization_id', $o->id)->first(['r.id', 'ro.name']),
            'notes' => DB::table('customer_notes as n')->leftJoin('staff_users as s', 's.id', '=', 'n.author_id')->where('n.organization_id', $o->id)->orderByDesc('n.pinned')->orderByDesc('n.created_at')->limit(50)->get(['n.id', 'n.body', 'n.pinned', 'n.created_at', 's.name as author']),
            'history' => DB::table('audit_logs')->where('auditable_type', 'organizations')->where('auditable_id', $o->id)->orderByDesc('created_at')->limit(30)->get(['id', 'event', 'actor_type', 'created_at', 'new_values']),
        ]));
    }

    public function update(Request $request, string $organization): JsonResponse
    {
        $o = Organization::query()->findOrFail($organization);
        $d = $request->validate(['status' => ['sometimes', Rule::in(['active', 'suspended', 'closed'])], 'tags' => ['sometimes', 'array', 'max:20'], 'tags.*' => ['string', 'max:30', 'regex:/^[a-z0-9][a-z0-9 _-]*$/i'],
            'parent_id' => ['sometimes', 'nullable', 'string', 'size:26', 'exists:organizations,id']]);
        if (array_key_exists('parent_id', $d) && $d['parent_id'] !== null) {
            $this->assertNoCycle($o, $d['parent_id']);
        }
        if (isset($d['tags'])) {
            $d['tags'] = array_values(array_unique(array_map('strtolower', $d['tags'])));
        }
        $old = array_intersect_key($o->only(array_keys($d)), $d);
        $o->forceFill($d)->save();
        $this->audit->record('customer.updated', $o, $old, $d, [], $request->user());

        return $this->show($organization);
    }

    public function addNote(Request $request, string $organization): JsonResponse
    {
        $d = $request->validate(['body' => ['required', 'string', 'min:2', 'max:4000'], 'pinned' => ['sometimes', 'boolean']]);
        /** @var StaffUser $staff */
        $staff = $request->user();
        $o = Organization::query()->findOrFail($organization);
        DB::table('customer_notes')->insert(['id' => strtolower((string) Str::ulid()), 'organization_id' => $o->id, 'author_id' => $staff->id, 'body' => $d['body'], 'pinned' => $d['pinned'] ?? false, 'created_at' => now(), 'updated_at' => now()]);
        $this->audit->record('customer.note_added', $o, null, null, [], $staff);

        return $this->show($organization);
    }

    public function enterprises(Request $request): JsonResponse
    {
        $q = DB::table('enterprise_accounts as e')->join('organizations as o', 'o.id', '=', 'e.organization_id')->leftJoin('staff_users as m', 'm.id', '=', 'e.account_manager_id')
            ->when($request->query('status'), fn ($w, $s) => $w->whereIn('e.status', explode(',', (string) $s)))
            ->selectRaw("e.*, o.name as organization, m.name as account_manager, case when e.contract_end is null then null else (e.contract_end - current_date) end as days_to_renewal,
                (select coalesce(sum(case b.cycle when 'monthly' then b.amount when 'quarterly' then b.amount/3 when 'semiannual' then b.amount/6 when 'annual' then b.amount/12 else 0 end), 0)::text from subscriptions b where b.organization_id = o.id and b.status in ('active','past_due') and b.currency = e.currency) as current_monthly");
        ListQuery::sort($q, $request, ['contract_end' => 'e.contract_end', 'organization' => 'o.name', 'committed_monthly' => 'e.committed_monthly'], 'contract_end');
        $page = $q->paginate(ListQuery::perPage($request));

        return ApiResponse::ok($page->items(), ['pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]]);
    }

    public function saveEnterprise(Request $request, string $organization): JsonResponse
    {
        $o = Organization::query()->findOrFail($organization);
        $d = $request->validate(['tier' => ['required', Rule::in(['enterprise', 'strategic', 'public-sector'])], 'status' => ['required', Rule::in(['prospect', 'active', 'churned'])],
            'account_manager_id' => ['nullable', 'string', 'size:26', 'exists:staff_users,id'], 'contract_start' => ['nullable', 'date'], 'contract_end' => ['nullable', 'date', 'after_or_equal:contract_start'],
            'committed_monthly' => ['nullable', 'numeric', 'min:0', 'required_with:currency'], 'currency' => ['nullable', 'required_with:committed_monthly', Rule::in((array) config('nelsis.money.enabled_currencies'))],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:180'], 'notes' => ['nullable', 'string', 'max:4000']]);
        $e = EnterpriseAccount::query()->firstOrNew(['organization_id' => $o->id]);
        $e->forceFill($d)->save();

        return $this->show($organization);
    }

    public function removeEnterprise(string $organization): JsonResponse
    {
        EnterpriseAccount::query()->where('organization_id', $organization)->firstOrFail()->delete();

        return $this->show($organization);
    }

    private function assertNoCycle(Organization $o, string $parentId): void
    {
        if ($parentId === $o->id) {
            throw ApiException::make('organization.parent_invalid', 'An organisation cannot be its own parent.', 422);
        }
        // Walk up from the proposed parent; if we meet this organisation, the move would create a loop.
        $cursor = $parentId;
        for ($i = 0; $i < 20 && $cursor; $i++) {
            if ($cursor === $o->id) {
                throw ApiException::make('organization.parent_invalid', 'That would make the organisation its own ancestor.', 422);
            }
            $cursor = DB::table('organizations')->where('id', $cursor)->value('parent_id');
        }
        if (DB::table('organizations')->where('id', $parentId)->value('parent_id') !== null) {
            throw ApiException::make('organization.parent_invalid', 'Groups are one level deep: choose a parent that is not itself a subsidiary.', 422);
        }
    }
}
