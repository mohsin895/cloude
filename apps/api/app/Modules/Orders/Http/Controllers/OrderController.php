<?php

declare(strict_types=1);

namespace App\Modules\Orders\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Core\Support\Money\MoneyMath;
use App\Modules\Companies\Services\OrganizationContext;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Cart;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\CartService;
use App\Modules\Orders\Services\Checkout;
use App\Modules\Orders\Services\OrderActions;
use App\Modules\Orders\Services\OrderPresenter;
use App\Modules\Orders\Services\OrderStateMachine;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentGateway;
use App\Modules\Payments\Services\GatewayRegistry;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Portal\Services\ListQuery;
use App\Modules\Wallets\Models\Wallet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Checkout, order tracking and paying, inside /organizations/{organization} (org.member). Placing an
 * order needs services.manage; paying needs billing.manage or services.manage; viewing needs either
 * billing.view or services.view.
 */
final class OrderController
{
    public function __construct(
        private readonly CartService $carts,
        private readonly Checkout $checkout,
        private readonly OrderPresenter $present,
        private readonly PaymentService $payments,
        private readonly GatewayRegistry $gateways,
        private readonly OrderActions $actions,
    ) {}

    /** What the checkout page needs: the priced cart, payment methods, saved details and the terms. */
    public function checkoutOptions(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.manage');
        $user = $this->user($request);
        [$cart] = $this->carts->resolve($user, null);
        $country = $request->query('country');
        if (is_string($country) && preg_match('/^[A-Za-z]{2}$/', $country) && $cart->exists) {
            $this->carts->settings($cart, ['country' => $country]);
        }
        $org = $ctx->organization;
        $address = $org->addresses()->where('type', 'billing')->orderByDesc('is_default')->latest()->first();

        return ApiResponse::ok([
            'cart' => $this->carts->price($cart, $org->id),
            'payment_methods' => $this->gateways->available($cart->currency)->map(fn (PaymentGateway $g) => [
                'code' => $g->code, 'name' => $g->name, 'description' => $g->description, 'driver' => $g->driver, 'test_mode' => $g->test_mode,
                'balance_minor' => $g->driver === 'wallet' ? $this->walletMinor($org->id, $cart->currency) : null,
            ])->values(),
            'contact' => ['name' => $user->name, 'email' => $user->email, 'phone' => $user->phone, 'email_verified' => $user->email_verified_at !== null],
            'company' => ['name' => $org->legal_name ?? $org->name, 'tax_id' => $org->tax_id],
            'billing_address' => $address ? ['line1' => $address->line1, 'line2' => $address->line2, 'city' => $address->city, 'region' => $address->region,
                'postal_code' => $address->postal_code, 'country' => $address->country_code] : ['country' => $org->country_code],
            'countries' => CartController::countries(),
            'terms' => ['version' => (string) config('nelsis.legal.terms_version'), 'url' => config('nelsis.legal.terms_url'), 'refund_policy_url' => config('nelsis.legal.refund_policy_url')],
        ]);
    }

    public function checkout(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.manage');
        $user = $this->user($request);
        if (! $user->email_verified_at) {
            throw ApiException::make('checkout.email_unverified', 'Verify your email address before placing an order.', 403);
        }
        if ($ctx->organization->status !== 'active') {
            throw ApiException::make('checkout.organization_inactive', 'This organisation cannot place orders right now. Contact support.', 403);
        }
        $data = $request->validate([
            'contact.name' => ['required', 'string', 'max:120'],
            'contact.email' => ['required', 'email', 'max:191'],
            'contact.phone' => ['nullable', 'string', 'max:32', 'regex:/^\+?[0-9 ()-]{6,32}$/'],
            'company' => ['nullable', 'array'],
            'company.name' => ['nullable', 'string', 'max:200'],
            'company.tax_id' => ['nullable', 'string', 'max:64'],
            'billing_address.line1' => ['required', 'string', 'max:200'],
            'billing_address.line2' => ['nullable', 'string', 'max:200'],
            'billing_address.city' => ['required', 'string', 'max:120'],
            'billing_address.region' => ['nullable', 'string', 'max:120'],
            'billing_address.postal_code' => ['nullable', 'string', 'max:20'],
            'billing_address.country' => ['required', 'string', 'size:2', Rule::exists('countries', 'code')->where(fn ($q) => $q->whereRaw('sanctioned = false'))],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'expected_total_minor' => ['required', 'integer', 'min:0'],
            'accept_terms' => ['accepted'],
            'save_address' => ['sometimes', 'boolean'],
            // What the visitor agreed to and the browser identifiers needed to match the sale to a click. Never an email or phone number.
            'tracking' => ['sometimes', 'nullable', 'array:consent,ga_client_id,fbp,fbc,source_url'],
            'tracking.consent' => ['required_with:tracking', 'array:analytics,marketing'],
            'tracking.consent.analytics' => ['required_with:tracking.consent', 'boolean'],
            'tracking.consent.marketing' => ['required_with:tracking.consent', 'boolean'],
            'tracking.ga_client_id' => ['nullable', 'string', 'max:40', 'regex:/^[0-9]{1,12}\.[0-9]{1,12}$/'],
            'tracking.fbp' => ['nullable', 'string', 'max:80', 'regex:/^fb\.[0-9]\.[0-9]{10,14}\.[0-9]{1,20}$/'],
            'tracking.fbc' => ['nullable', 'string', 'max:200', 'regex:/^fb\.[0-9]\.[0-9]{10,14}\.[A-Za-z0-9_-]{1,180}$/'],
            'tracking.source_url' => ['nullable', 'string', 'max:500', 'url:http,https'],
        ], ['accept_terms.accepted' => 'Accept the Terms of Service to place your order.']);

        [$cart] = $this->carts->resolve($user, null);
        if (! $cart->exists) {
            // A second submit of a cart that was just ordered (another tab, a retry with a new key) gets that order back.
            $cart = Cart::query()->where(['user_id' => $user->id, 'status' => 'converted', 'organization_id' => $ctx->organization->id])
                ->where('updated_at', '>', now()->subMinutes(15))->latest('updated_at')->first()
                ?? throw ApiException::make('checkout.cart_empty', 'Your cart is empty.', 422);
        }
        // A registry needs a reachable registrant: a phone number and postcode are required whenever a domain is registered or transferred in.
        if ($cart->items()->whereIn('kind', ['domain_register', 'domain_transfer'])->exists()) {
            $missing = [];
            if (trim((string) ($data['contact']['phone'] ?? '')) === '') {
                $missing['contact.phone'] = ['A phone number is required to register or transfer a domain.'];
            }
            if (trim((string) ($data['billing_address']['postal_code'] ?? '')) === '') {
                $missing['billing_address.postal_code'] = ['A postcode is required to register or transfer a domain.'];
            }
            if ($missing) {
                throw ValidationException::withMessages($missing);
            }
        }
        $result = $this->checkout->place($user, $ctx->organization, $cart, $data + [
            'idempotency_key' => (string) $request->header('Idempotency-Key'), 'ip' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);
        $body = $this->present->detail($result['order'], false);

        return $result['duplicate'] ? ApiResponse::ok($body, ['duplicate' => true]) : ApiResponse::created($body);
    }

    public function index(Request $request): JsonResponse
    {
        $ctx = $this->viewer($request);
        $q = Order::query()->withCount('items')->where('organization_id', $ctx->organization->id)
            ->when($request->query('status'), fn ($w, $s) => $w->whereIn('status', array_intersect(explode(',', (string) $s), OrderStateMachine::STATUSES)))
            ->orderByDesc('created_at');
        $page = $q->paginate(ListQuery::perPage($request));

        return ApiResponse::ok($page->through(fn (Order $o) => $this->present->summary($o)));
    }

    public function show(Request $request, string $organization, string $order): JsonResponse
    {
        $ctx = $this->viewer($request);

        return ApiResponse::ok($this->present->detail($this->find($ctx, $order), false) + [
            'can_manage' => $ctx->can('services.manage') || $ctx->can('billing.manage'),
            'payment_methods' => $this->methods($this->find($ctx, $order)),
        ]);
    }

    public function cancel(Request $request, string $organization, string $order): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        if (! $ctx->can('services.manage') && ! $ctx->can('billing.manage')) {
            $ctx->authorize('services.manage');
        }
        $o = $this->actions->cancel($this->find($ctx, $order), 'Cancelled by the customer.', $this->user($request), 'customer');

        return ApiResponse::ok($this->present->detail($o, false));
    }

    /** Start or resume a payment. Idempotency-Key protected at the route. */
    public function pay(Request $request, string $organization, string $order): JsonResponse
    {
        $ctx = $this->payer($request);
        $data = $request->validate(['method' => ['required', 'string', 'max:40'], 'return_url' => ['required', 'url', 'max:500']]);
        $base = rtrim((string) config('nelsis.portal_url'), '/');
        if (! str_starts_with($data['return_url'], $base.'/')) {
            throw ApiException::make('payments.return_url', 'The return address must be on this website.', 422);
        }
        $result = $this->payments->start($this->find($ctx, $order), $data['method'], $this->user($request), strtok($data['return_url'], '?') ?: $data['return_url']);

        return ApiResponse::ok(['payment' => ['id' => $result['payment']->id, 'status' => $result['payment']->status, 'reference' => $result['payment']->reference], 'next' => $result['next']]);
    }

    /** The customer is back from the payment page. We ask the provider; the query string decides nothing. */
    public function checkPayment(Request $request, string $organization, string $order, string $payment): JsonResponse
    {
        $ctx = $this->viewer($request);
        $o = $this->find($ctx, $order);
        $p = Payment::query()->where(['order_id' => $o->id, 'id' => $payment])->first() ?? throw ApiException::make('payments.not_found', 'Payment not found.', 404);
        $params = array_filter((array) $request->input('params', []), fn ($v, $k) => in_array($k, ['val_id'], true) && is_string($v), ARRAY_FILTER_USE_BOTH);
        $p = $this->payments->checkReturn($p, $params);

        return ApiResponse::ok(['payment' => ['id' => $p->id, 'status' => $p->status, 'failure_reason' => $p->failure_reason, 'reference' => $p->reference],
            'order' => $this->present->summary($o->refresh())]);
    }

    public function reportTransfer(Request $request, string $organization, string $order, string $payment): JsonResponse
    {
        $ctx = $this->payer($request);
        $data = $request->validate(['reference' => ['required', 'string', 'min:3', 'max:115']]);
        $o = $this->find($ctx, $order);
        $p = Payment::query()->where(['order_id' => $o->id, 'id' => $payment])->first() ?? throw ApiException::make('payments.not_found', 'Payment not found.', 404);
        $this->payments->reportBankTransfer($p, $data['reference'], $this->user($request));

        return ApiResponse::ok($this->present->detail($o->refresh(), false));
    }

    /** @return list<array<string, mixed>> */
    private function methods(Order $o): array
    {
        return $this->gateways->available($o->currency)->map(fn (PaymentGateway $g) => [
            'code' => $g->code, 'name' => $g->name, 'description' => $g->description, 'driver' => $g->driver, 'test_mode' => $g->test_mode,
            'balance_minor' => $g->driver === 'wallet' ? $this->walletMinor($o->organization_id, $o->currency) : null,
        ])->values()->all();
    }

    private function walletMinor(string $orgId, string $currency): int
    {
        $balance = Wallet::query()->where(['organization_id' => $orgId, 'currency' => $currency, 'status' => 'active'])->first()?->balance;

        return $balance ? MoneyMath::toMinor($balance) : 0;
    }

    private function viewer(Request $request): OrganizationContext
    {
        $ctx = OrganizationContext::of($request);
        if (! $ctx->can('billing.view') && ! $ctx->can('services.view')) {
            $ctx->authorize('billing.view');
        }

        return $ctx;
    }

    private function payer(Request $request): OrganizationContext
    {
        $ctx = OrganizationContext::of($request);
        if (! $ctx->can('billing.manage') && ! $ctx->can('services.manage')) {
            $ctx->authorize('billing.manage');
        }

        return $ctx;
    }

    private function find(OrganizationContext $ctx, string $id): Order
    {
        $o = preg_match('/^[0-9a-z]{26}$/', $id) ? Order::query()->where(['organization_id' => $ctx->organization->id, 'id' => $id])->first() : null;

        return $o ?? throw ApiException::make('order.not_found', 'Order not found.', 404);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
