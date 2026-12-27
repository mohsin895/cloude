<?php

declare(strict_types=1);

namespace App\Modules\Portal\Http\Controllers;

use App\Core\Http\ApiResponse;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Companies\Services\OrganizationContext;
use App\Modules\Portal\Services\ListQuery;
use App\Modules\Portal\Services\ServiceReader;
use App\Modules\Portal\Services\ServiceTypes;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Overview for one organisation, built from live data. Sections the caller's role may not see are
 * omitted (null), not zeroed, so a technical member never sees billing figures.
 */
final class DashboardController
{
    public function __construct(private readonly ServiceReader $services, private readonly TimePresenter $time) {}

    public function __invoke(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $org = $ctx->organization->id;
        $user = $request->user();

        return ApiResponse::ok([
            'organization' => ['id' => $org, 'name' => $ctx->organization->name, 'role' => $ctx->role],
            'services' => $ctx->can('services.view') ? $this->services($org) : null,
            'servers' => $ctx->can('services.view') ? $this->services->filtered($org, [])->whereIn('p.slug', array_merge(...array_map(fn ($t) => ServiceTypes::slugs($t), ServiceTypes::SERVER_TYPES)))
                ->orderByRaw("case s.status when 'suspended' then 0 when 'failed' then 1 when 'provisioning' then 2 else 3 end")->orderBy('s.created_at')->limit(6)->get()
                ->map(fn ($r) => $this->services->present($r)) : null,
            'domain_alerts' => $ctx->can('services.view') ? DB::table('domains')->where('organization_id', $org)
                ->where(fn ($q) => $q->where('expires_at', '<', now()->addDays(60))->orWhereIn('status', ['expired', 'redemption']))
                ->whereNotIn('status', ['transferred_out', 'pending_delete'])->orderBy('expires_at')->limit(5)->get()
                ->map(fn ($d) => ['id' => $d->id, 'fqdn' => $d->fqdn, 'status' => $d->status, 'auto_renew' => (bool) $d->auto_renew,
                    'expires_at' => $this->iso($d->expires_at), 'days_to_expiry' => $d->expires_at ? (int) floor(now()->diffInDays(CarbonImmutable::parse($d->expires_at), false)) : null]) : null,
            'email' => $ctx->can('services.view') ? $this->email($org) : null,
            'billing' => $ctx->can('billing.view') ? [
                'outstanding' => BillingController::outstanding($org),
                'upcoming_invoices' => DB::table('invoices')->where('organization_id', $org)->whereIn('status', ['unpaid', 'partially_paid', 'overdue'])->orderBy('due_at')->limit(4)->get()
                    ->map(fn ($i) => ['id' => $i->id, 'number' => $i->number, 'currency' => $i->currency, 'balance_minor' => ListQuery::minor($i->total, $i->currency) - ListQuery::minor($i->amount_paid, $i->currency),
                        'due_at' => $this->iso($i->due_at), 'overdue' => $i->due_at && CarbonImmutable::parse($i->due_at)->isPast()]),
                'recent_transactions' => DB::table('payments as p')->join('payment_gateways as g', 'g.id', '=', 'p.payment_gateway_id')->where('p.organization_id', $org)
                    ->orderByDesc('p.created_at')->limit(5)->get(['p.id', 'p.status', 'p.amount', 'p.currency', 'p.method', 'p.created_at', 'g.name as gateway'])
                    ->map(fn ($p) => ['id' => $p->id, 'status' => $p->status, 'method' => $p->method ?? $p->gateway, 'currency' => $p->currency, 'amount_minor' => ListQuery::minor($p->amount, $p->currency), 'at' => $this->iso($p->created_at)]),
                'wallets' => DB::table('wallets')->where('organization_id', $org)->get()->map(fn ($w) => ['currency' => $w->currency, 'balance_minor' => ListQuery::minor($w->balance, $w->currency)]),
            ] : null,
            'support' => $ctx->can('support.view') ? [
                'open' => DB::table('tickets')->where('organization_id', $org)->whereIn('status', ['open', 'awaiting_customer', 'awaiting_staff', 'on_hold'])->count(),
                'awaiting_you' => DB::table('tickets')->where(['organization_id' => $org, 'status' => 'awaiting_customer'])->count(),
                'recent' => DB::table('tickets')->where('organization_id', $org)->orderByDesc('updated_at')->limit(4)->get(['id', 'number', 'subject', 'status', 'priority', 'updated_at'])
                    ->map(fn ($t) => ['id' => $t->id, 'number' => $t->number, 'subject' => $t->subject, 'status' => $t->status, 'priority' => $t->priority, 'updated_at' => $this->iso($t->updated_at)]),
            ] : null,
            'notifications' => [
                'unread' => $user->unreadNotifications()->count(),
                'latest' => $user->notifications()->limit(5)->get()->map(fn ($n) => ['id' => $n->id, 'title' => $n->data['title'] ?? null, 'read' => $n->getAttribute('read_at') !== null, 'at' => $this->time->iso($n->getAttribute('created_at'))]),
            ],
            'permissions' => $ctx->permissions,
        ]);
    }

    /** @return array<string, mixed> */
    private function services(string $org): array
    {
        $rows = DB::table('services as s')->join('products as p', 'p.id', '=', 's.product_id')->where('s.organization_id', $org)
            ->whereNotIn('s.status', ['terminated', 'cancelled'])->select('p.slug', 's.status', DB::raw('count(*) as n'))->groupBy('p.slug', 's.status')->get();
        $byType = [];
        $byStatus = [];
        foreach ($rows as $r) {
            $t = ServiceTypes::of($r->slug);
            $byType[$t] = ($byType[$t] ?? 0) + (int) $r->n;
            $byStatus[$r->status] = ($byStatus[$r->status] ?? 0) + (int) $r->n;
        }

        return ['active' => $byStatus['active'] ?? 0, 'total' => array_sum($byStatus), 'by_status' => $byStatus, 'by_type' => $byType];
    }

    /** @return array<string, int|null> */
    private function email(string $org): array
    {
        $domains = DB::table('mail_domains')->where('organization_id', $org)->get(['id', 'service_id']);
        $box = DB::table('mailboxes')->whereIn('mail_domain_id', $domains->pluck('id'))->selectRaw('count(*) as n, coalesce(sum(quota_mb), 0) as quota')->first();
        $used = EmailController::latestUsage($domains->pluck('service_id')->all(), 'storage_used_mb');

        return ['domains' => $domains->count(), 'mailboxes' => (int) $box->n, 'quota_mb' => (int) $box->quota, 'used_mb' => $used === [] ? null : (int) round(array_sum($used))];
    }

    private function iso(?string $ts): ?string
    {
        return $ts ? $this->time->iso(CarbonImmutable::parse($ts)) : null;
    }
}
