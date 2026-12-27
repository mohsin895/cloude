<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Core\Support\Money\MoneyMath;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Billing\Jobs\DeliverInvoice;
use App\Modules\Billing\Models\CreditNote;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Services\InvoicePdf;
use App\Modules\Billing\Services\InvoiceService;
use App\Modules\Billing\Services\UsageBilling;
use App\Modules\Billing\Services\WalletService;
use App\Modules\Companies\Services\OrganizationContext;
use App\Modules\Identity\Models\User;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentGateway;
use App\Modules\Payments\Services\GatewayRegistry;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Models\SubscriptionSchedule;
use App\Modules\Subscriptions\Services\SubscriptionEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;

/**
 * Customer billing inside /organizations/{organization}/billing: invoice PDFs and payment, adding
 * funds, plan changes with proration, and billing settings. billing.view to read, billing.manage to
 * pay, add funds, change plans or settings.
 */
final class PortalBillingController
{
    public function __construct(
        private readonly PaymentService $payments,
        private readonly GatewayRegistry $gateways,
        private readonly SubscriptionEngine $subscriptions,
        private readonly WalletService $wallets,
        private readonly TimePresenter $time,
    ) {}

    public function invoicePdf(Request $request, string $organization, string $invoice): Response
    {
        $inv = $this->invoice($request, $invoice, 'billing.view');
        if ($inv->status === 'draft') {
            throw ApiException::make('invoice.not_found', 'Invoice not found.', 404);
        }

        return $this->pdf(InvoicePdf::render($inv), "{$inv->number}.pdf");
    }

    public function creditNotePdf(Request $request, string $organization, string $note): Response
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('billing.view');
        $cn = CreditNote::query()->where(['organization_id' => $ctx->organization->id, 'id' => $note])->first() ?? throw ApiException::make('credit_note.not_found', 'Credit note not found.', 404);

        return $this->pdf(InvoicePdf::renderCreditNote($cn), "{$cn->number}.pdf");
    }

    public function pay(Request $request, string $organization, string $invoice): JsonResponse
    {
        $inv = $this->invoice($request, $invoice, 'billing.manage');
        $data = $request->validate(['method' => ['required', 'string', 'max:40'], 'return_url' => ['required', 'url', 'max:500']]);
        $result = $this->payments->startForInvoice($inv, $data['method'], $this->user($request), $this->returnBase($data['return_url']));

        return ApiResponse::ok(['payment' => ['id' => $result['payment']->id, 'status' => $result['payment']->status, 'reference' => $result['payment']->reference], 'next' => $result['next']]);
    }

    public function checkPayment(Request $request, string $organization, string $invoice, string $payment): JsonResponse
    {
        $inv = $this->invoice($request, $invoice, 'billing.view');
        $p = Payment::query()->where(['invoice_id' => $inv->id, 'id' => $payment])->first() ?? throw ApiException::make('payments.not_found', 'Payment not found.', 404);
        $params = array_filter((array) $request->input('params', []), fn ($v, $k) => $k === 'val_id' && is_string($v), ARRAY_FILTER_USE_BOTH);
        $p = $this->payments->checkReturn($p, $params);

        return ApiResponse::ok(['payment' => ['id' => $p->id, 'status' => $p->status, 'failure_reason' => $p->failure_reason, 'reference' => $p->reference],
            'invoice' => ['id' => $inv->id, 'number' => $inv->number, 'status' => $inv->refresh()->status, 'kind' => $inv->kind]]);
    }

    public function reportTransfer(Request $request, string $organization, string $invoice, string $payment): JsonResponse
    {
        $inv = $this->invoice($request, $invoice, 'billing.manage');
        $data = $request->validate(['reference' => ['required', 'string', 'min:3', 'max:115']]);
        $p = Payment::query()->where(['invoice_id' => $inv->id, 'id' => $payment])->first() ?? throw ApiException::make('payments.not_found', 'Payment not found.', 404);
        $this->payments->reportBankTransfer($p, $data['reference'], $this->user($request));

        return ApiResponse::ok(['status' => 'reported']);
    }

    public function resend(Request $request, string $organization, string $invoice): JsonResponse
    {
        $inv = $this->invoice($request, $invoice, 'billing.view');
        if (in_array($inv->status, ['draft', 'void'], true)) {
            throw ApiException::make('invoice.not_sendable', 'Only issued invoices can be emailed.', 409);
        }
        if (RateLimiter::tooManyAttempts('invoice-resend:'.$inv->id, 3)) {
            throw ApiException::make('rate_limited', 'This invoice was emailed several times recently. Try again later.', 429);
        }
        RateLimiter::hit('invoice-resend:'.$inv->id, 3600);
        DeliverInvoice::dispatch($inv->id, true);

        return ApiResponse::accepted(['recipients' => DeliverInvoice::recipients($inv->organization_id)]);
    }

    /** Add funds: a tax-free deposit invoice, then the chosen payment method. Idempotency-Key at the route. */
    public function deposit(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('billing.manage');
        $data = $request->validate([
            'currency' => ['required', 'string', 'size:3', Rule::in((array) config('nelsis.money.enabled_currencies'))],
            'amount_minor' => ['required', 'integer', 'min:1'], 'method' => ['required', 'string', 'max:40'], 'return_url' => ['required', 'url', 'max:500'],
        ]);
        $inv = $this->wallets->depositInvoice($ctx->organization, $data['currency'], (int) $data['amount_minor'], (string) $request->header('Idempotency-Key'));
        // The return address may name the deposit invoice, which only exists now: "__INVOICE__" is replaced by its id.
        $result = $this->payments->startForInvoice($inv, $data['method'], $this->user($request), $this->returnBase(str_replace('__INVOICE__', $inv->id, $data['return_url'])));

        return ApiResponse::ok(['invoice' => ['id' => $inv->id, 'number' => $inv->number], 'payment' => ['id' => $result['payment']->id, 'status' => $result['payment']->status], 'next' => $result['next']]);
    }

    public function subscription(Request $request, string $organization, string $subscription): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('billing.view');
        $sub = $this->sub($ctx, $subscription);
        $service = DB::table('services as s')->join('plans as pl', 'pl.id', '=', 's.plan_id')->join('products as p', 'p.id', '=', 's.product_id')
            ->where('s.id', $sub->service_id)->first(['s.id', 's.label', 's.status', 's.product_id', 'pl.id as plan_id', 'pl.name as plan', 'p.name as product']);
        $plans = $sub->billing_model === 'advance' ? DB::table('plans as pl')->join('plan_prices as pp', 'pp.plan_id', '=', 'pl.id')
            ->where(['pl.product_id' => $service->product_id, 'pl.status' => 'active', 'pp.cycle' => $sub->cycle, 'pp.currency' => $sub->currency])->whereNull('pp.pricing_region_id')
            ->where('pp.effective_from', '<=', now())->where(fn ($q) => $q->whereNull('pp.effective_to')->orWhere('pp.effective_to', '>', now()))
            ->whereIn('pl.visibility', ['public', 'unlisted'])->orderBy('pp.amount')->get(['pl.id', 'pl.name', 'pp.amount'])->unique('id')
            ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'amount_minor' => MoneyMath::toMinor(MoneyMath::of((string) $p->amount, $sub->currency)), 'current' => $p->id === $service->plan_id])->values() : [];

        return ApiResponse::ok([
            'id' => $sub->id, 'status' => $sub->status, 'billing_model' => $sub->billing_model, 'cycle' => $sub->cycle, 'currency' => $sub->currency,
            'amount_minor' => MoneyMath::toMinor($sub->amount), 'auto_renew' => $sub->auto_renew,
            'current_period_start' => $this->time->iso($sub->current_period_start), 'current_period_end' => $this->time->iso($sub->current_period_end),
            'cancel_at' => $sub->cancel_at ? $this->time->iso($sub->cancel_at) : null, 'suspended_at' => $sub->suspended_at ? $this->time->iso($sub->suspended_at) : null,
            'service' => ['id' => $service->id, 'label' => $service->label, 'status' => $service->status, 'product' => $service->product, 'plan' => $service->plan],
            'plans' => $plans,
            'schedules' => SubscriptionSchedule::query()->where('subscription_id', $sub->id)->where('status', 'pending')->orderBy('effective_at')->get()->map(fn (SubscriptionSchedule $s) => [
                'id' => $s->id, 'action' => $s->action, 'effective_at' => $this->time->iso($s->effective_at),
                'plan' => isset($s->payload['plan_id']) ? DB::table('plans')->where('id', $s->payload['plan_id'])->value('name') : null,
                'invoice_id' => $s->payload['invoice_id'] ?? null,
            ]),
            'usage_this_month' => UsageBilling::currentMonth($sub->id),
            'invoices' => Invoice::query()->where('subscription_id', $sub->id)->whereNotIn('status', ['draft'])->orderByDesc('issued_at')->limit(12)->get()
                ->map(fn (Invoice $i) => ['id' => $i->id, 'number' => $i->number, 'kind' => $i->kind, 'status' => $i->status, 'total_minor' => MoneyMath::toMinor($i->total),
                    'issued_at' => $this->time->iso($i->issued_at), 'period_start' => $i->period_start ? $this->time->iso($i->period_start) : null]),
            'can_manage' => $ctx->can('billing.manage'),
        ]);
    }

    public function previewChange(Request $request, string $organization, string $subscription): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('billing.view');
        $data = $request->validate(['plan_id' => ['required', 'string', 'size:26']]);

        return ApiResponse::ok($this->subscriptions->previewChange($this->sub($ctx, $subscription), $data['plan_id']));
    }

    public function changePlan(Request $request, string $organization, string $subscription): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('billing.manage');
        $data = $request->validate(['plan_id' => ['required', 'string', 'size:26'], 'when' => ['required', Rule::in(['now', 'period_end'])], 'expected_charge_minor' => ['required', 'integer', 'min:0']]);
        $sub = $this->sub($ctx, $subscription);
        $preview = $this->subscriptions->previewChange($sub, $data['plan_id']);
        // Proration is time-based; a few minutes between preview and confirmation may lower the charge, never raise it.
        if ($preview['charge_minor'] > (int) $data['expected_charge_minor']) {
            throw ApiException::make('subscription.charge_changed', 'The amount changed since you reviewed it. Check the new amount and confirm again.', 409, ['preview' => $preview]);
        }
        $r = $this->subscriptions->changePlan($sub, $data['plan_id'], $data['when'], $this->user($request));

        return ApiResponse::ok(['applied' => $r['applied'], 'schedule_id' => $r['schedule']->id, 'effective_at' => $this->time->iso($r['schedule']->effective_at),
            'invoice' => $r['invoice'] ? ['id' => $r['invoice']->id, 'number' => $r['invoice']->number, 'total_minor' => MoneyMath::toMinor($r['invoice']->total)] : null]);
    }

    public function cancelSchedule(Request $request, string $organization, string $subscription, string $schedule): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('billing.manage');
        $sub = $this->sub($ctx, $subscription);
        $s = SubscriptionSchedule::query()->where(['subscription_id' => $sub->id, 'id' => $schedule, 'status' => 'pending'])->first()
            ?? throw ApiException::make('schedule.not_found', 'There is no pending change to cancel.', 404);
        if (! empty($s->payload['invoice_id'])) {
            $inv = Invoice::query()->find($s->payload['invoice_id']);
            if ($inv && $inv->amount_paid->isPositive()) {
                throw ApiException::make('schedule.paid', 'This upgrade is already paid.', 409);
            }
            if ($inv) {
                app(InvoiceService::class)->void($inv, 'Plan change withdrawn by the customer');
            }
        }
        $s->forceFill(['status' => 'cancelled', 'result' => 'Withdrawn by the customer.'])->save();

        return ApiResponse::noContent();
    }

    public function settings(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        if ($request->isMethod('get')) {
            $ctx->authorize('billing.view');
        } else {
            $ctx->authorize('billing.manage');
            $data = $request->validate(['auto_pay_from_wallet' => ['sometimes', 'boolean'], 'billing_email' => ['sometimes', 'nullable', 'email', 'max:191']]);
            $ctx->organization->forceFill($data)->save();
        }
        $o = $ctx->organization->refresh();

        return ApiResponse::ok(['auto_pay_from_wallet' => $o->auto_pay_from_wallet, 'billing_email' => $o->billing_email]);
    }

    /** Payment methods for an open invoice (order invoices are paid from their order). @return list<array<string, mixed>> */
    public function methodsFor(Invoice $inv): array
    {
        if ($inv->order_id || ! in_array($inv->status, ['unpaid', 'partially_paid', 'overdue'], true)) {
            return [];
        }
        $balance = DB::table('wallets')->where(['organization_id' => $inv->organization_id, 'currency' => $inv->currency, 'status' => 'active'])->value('balance');

        return $this->gateways->available($inv->currency)->reject(fn (PaymentGateway $g) => $g->driver === 'wallet' && $inv->kind === 'deposit')
            ->map(fn (PaymentGateway $g) => ['code' => $g->code, 'name' => $g->name, 'driver' => $g->driver, 'test_mode' => $g->test_mode,
                'balance_minor' => $g->driver === 'wallet' ? MoneyMath::toMinor(MoneyMath::of((string) ($balance ?? '0'), $inv->currency)) : null])->values()->all();
    }

    private function invoice(Request $request, string $id, string $permission): Invoice
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize($permission);
        $inv = preg_match('/^[0-9a-z]{26}$/', $id) ? Invoice::query()->where(['organization_id' => $ctx->organization->id, 'id' => $id])->first() : null;

        return $inv ?? throw ApiException::make('invoice.not_found', 'Invoice not found.', 404);
    }

    private function sub(OrganizationContext $ctx, string $id): Subscription
    {
        return Subscription::query()->where(['organization_id' => $ctx->organization->id, 'id' => $id])->first() ?? throw ApiException::make('subscription.not_found', 'Subscription not found.', 404);
    }

    private function returnBase(string $url): string
    {
        $base = rtrim((string) config('nelsis.portal_url'), '/');
        if (! str_starts_with($url, $base.'/')) {
            throw ApiException::make('payments.return_url', 'The return address must be on this website.', 422);
        }

        return strtok($url, '?') ?: $url;
    }

    private function pdf(string $bytes, string $filename): Response
    {
        return new Response($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$filename.'"', 'Cache-Control' => 'no-store, private']);
    }

    private function user(Request $request): User
    {
        /** @var User $u */
        $u = $request->user();

        return $u;
    }
}
