<?php

declare(strict_types=1);

namespace App\Modules\Orders\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Compute\Services\ComputeOrdering;
use App\Modules\Domains\Services\DomainPricer;
use App\Modules\Domains\Services\DomainRules;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Cart;
use App\Modules\Orders\Models\CartItem;
use App\Modules\Pricing\Services\QuoteCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Carts hold configurations, never prices. Every read re-prices each item through the pricing engine
 * (plans) or the domain pricer (domains), so a cart can never show a stale or tampered amount.
 *
 * A guest cart is identified by a random token (only its SHA-256 is stored); a signed-in customer has
 * one active cart, and their guest cart is merged into it when they sign in (claim()).
 */
final class CartService
{
    public function __construct(private readonly QuoteCalculator $quotes, private readonly DomainPricer $domains) {}

    /** @return array{0: Cart, 1: string|null} the cart and, when a guest cart was created, its new token */
    public function resolve(?User $user, ?string $token, bool $create = false): array
    {
        $cart = null;
        if ($user) {
            $cart = Cart::query()->where(['user_id' => $user->id, 'status' => 'active'])->latest()->first();
        } elseif ($token) {
            $cart = Cart::query()->where(['session_token_hash' => hash('sha256', $token), 'status' => 'active'])->where('expires_at', '>', now())->first();
        }
        if ($cart || ! $create) {
            return [$cart ?? (new Cart)->forceFill(['currency' => config('nelsis.money.default_currency'), 'country' => null, 'coupon_code' => null, 'expires_at' => null, 'status' => 'active']), null];
        }
        $newToken = $user ? null : Str::random(48);
        $cart = Cart::query()->create([
            'user_id' => $user?->id, 'session_token_hash' => $newToken ? hash('sha256', $newToken) : null,
            'currency' => config('nelsis.money.default_currency'), 'status' => 'active',
            'expires_at' => now()->addDays((int) config('nelsis.orders.cart_ttl_days', 30)), 'last_activity_at' => now(),
        ]);

        return [$cart, $newToken];
    }

    /**
     * @param  array{kind:string, plan_id?:string, cycle?:string, quantity?:int, config?:array<string, mixed>, domain?:string|null, years?:int}  $in
     */
    public function add(Cart $cart, array $in, ?string $organizationId): CartItem
    {
        if ($cart->items()->count() >= (int) config('nelsis.orders.max_cart_items', 25)) {
            throw ApiException::make('cart.full', 'Your cart is full. Check out or remove something first.', 422);
        }
        $attrs = $this->normalise($in);
        $quote = $this->quoteFor($attrs, $cart->currency, $cart->country, $cart->coupon_code, $organizationId, $cart->id);
        $blocking = $this->blocking($quote);
        if ($blocking !== []) {
            throw ApiException::make('cart.item_invalid', $blocking[0]['message'], 422, ['issues' => $blocking]);
        }
        if ($attrs['kind'] !== 'service' && $cart->items()->where('domain', $attrs['domain'])->exists()) {
            throw ApiException::make('cart.duplicate_domain', "{$attrs['domain']} is already in your cart.", 422);
        }

        $item = $cart->items()->create($attrs);
        $this->touch($cart);

        return $item;
    }

    /** @param  array<string, mixed>  $in */
    public function update(Cart $cart, CartItem $item, array $in, ?string $organizationId): CartItem
    {
        $attrs = $this->normalise(array_merge(['kind' => $item->kind, 'plan_id' => $item->plan_id, 'cycle' => $item->cycle, 'quantity' => $item->quantity,
            'config' => $item->config ?? [], 'domain' => $item->domain, 'years' => $item->years], $in, ['kind' => $item->kind]));
        $quote = $this->quoteFor($attrs, $cart->currency, $cart->country, $cart->coupon_code, $organizationId, $cart->id, $item->id);
        if (($blocking = $this->blocking($quote)) !== []) {
            throw ApiException::make('cart.item_invalid', $blocking[0]['message'], 422, ['issues' => $blocking]);
        }
        $item->fill($attrs)->save();
        $this->touch($cart);

        return $item;
    }

    /** @param  array{currency?:string, coupon_code?:string|null, country?:string|null, organization_id?:string|null}  $in */
    public function settings(Cart $cart, array $in): Cart
    {
        if (isset($in['currency'])) {
            $cur = strtoupper($in['currency']);
            if (! in_array($cur, (array) config('nelsis.money.enabled_currencies'), true)) {
                throw ApiException::make('currency.unsupported', "Prices are not available in {$cur}.", 422);
            }
            $cart->currency = $cur;
        }
        if (array_key_exists('coupon_code', $in)) {
            $code = trim((string) $in['coupon_code']);
            $cart->coupon_code = $code === '' ? null : strtoupper($code);
        }
        if (array_key_exists('country', $in)) {
            $cart->country = $in['country'] ? strtoupper((string) $in['country']) : null;
        }
        $this->touch($cart);

        return $cart;
    }

    /** Merge a guest cart into the customer's cart after sign-in. Same item twice is kept once. */
    public function claim(User $user, string $token): Cart
    {
        return DB::transaction(function () use ($user, $token) {
            [$mine] = $this->resolve($user, null, true);
            $guest = Cart::query()->where(['session_token_hash' => hash('sha256', $token), 'status' => 'active'])->lockForUpdate()->first();
            if (! $guest || $guest->id === $mine->id) {
                return $mine;
            }
            $existing = $mine->items()->get()->map(fn (CartItem $i) => $this->fingerprint($i->toArray()))->all();
            foreach ($guest->items()->get() as $item) {
                if (! in_array($this->fingerprint($item->toArray()), $existing, true) && $mine->items()->count() < (int) config('nelsis.orders.max_cart_items', 25)) {
                    $item->forceFill(['cart_id' => $mine->id])->save();
                }
            }
            if ($mine->items()->count() === 0 || $guest->updated_at > $mine->updated_at) {
                $mine->currency = $guest->currency;
                $mine->coupon_code ??= $guest->coupon_code;
                $mine->country ??= $guest->country;
            }
            $guest->items()->delete();
            $guest->delete();
            $this->touch($mine);

            return $mine;
        });
    }

    /**
     * Price the whole cart. Each item is quoted on its own; the cart's code is offered to every item and
     * counts as applied when at least one item takes it.
     *
     * @return array<string, mixed>
     */
    public function price(Cart $cart, ?string $organizationId): array
    {
        $items = $cart->exists ? $cart->items()->orderBy('created_at')->get() : collect();
        $plans = DB::table('plans as pl')->join('products as p', 'p.id', '=', 'pl.product_id')->whereIn('pl.id', $items->pluck('plan_id')->filter()->all())
            ->get(['pl.id', 'pl.slug', 'pl.name', 'p.slug as product_slug', 'p.name as product_name', 'p.requires_domain'])->keyBy('id');

        $out = [];
        $codeApplied = false;
        $codeIssues = [];
        $sum = ['due_today_minor' => 0, 'renewal_minor' => 0, 'discount_minor' => 0, 'tax_minor' => 0, 'setup_minor' => 0];
        $inclusive = false;
        $blocking = [];
        foreach ($items as $item) {
            $quote = $this->quoteFor($item->toArray(), $cart->currency, $cart->country, $cart->coupon_code, $organizationId, $cart->id, $item->id);
            foreach ($quote['discounts'] as $d) {
                $codeApplied = $codeApplied || ($cart->coupon_code && strcasecmp((string) ($d['code'] ?? ''), $cart->coupon_code) === 0);
            }
            $issues = [];
            foreach ($quote['issues'] as $issue) {
                str_starts_with($issue['code'], 'promo.') ? $codeIssues[] = $issue['message'] : $issues[] = $issue;
            }
            $blocking = array_merge($blocking, $issues);
            if ($quote['totals']) {
                foreach ($sum as $k => $_) {
                    $sum[$k] += (int) $quote['totals'][$k];
                }
                $inclusive = $inclusive || $quote['totals']['tax_inclusive'];
            }
            $plan = $item->plan_id ? $plans->get($item->plan_id) : null;
            $out[] = [
                'id' => $item->id, 'kind' => $item->kind, 'quantity' => $item->quantity, 'cycle' => $item->cycle, 'years' => $item->years, 'domain' => $item->domain,
                'config' => $item->config ?? (object) [],
                'plan' => $plan ? ['id' => $plan->id, 'slug' => $plan->slug, 'name' => $plan->name, 'requires_domain' => (bool) $plan->requires_domain] : null,
                'product' => $plan ? ['slug' => $plan->product_slug, 'name' => $plan->product_name] : null,
                'title' => $plan ? "{$plan->product_name} — {$plan->name}" : ($item->kind === 'domain_transfer' ? 'Domain transfer' : ($item->kind === 'domain_renew' ? 'Domain renewal' : 'Domain registration')),
                'location' => $quote['location'] ?? null,
                'lines' => $quote['lines'], 'discounts' => $quote['discounts'], 'taxes' => $quote['taxes'], 'totals' => $quote['totals'],
                'issues' => $issues, 'warnings' => $quote['warnings'],
            ];
        }
        $coupon = null;
        if ($cart->coupon_code) {
            $coupon = ['code' => $cart->coupon_code, 'applied' => $codeApplied,
                'message' => $codeApplied ? null : ($codeIssues[0] ?? 'This code does not apply to anything in your cart.')];
        }

        return [
            'id' => $cart->exists ? $cart->id : null,
            'currency' => $cart->currency,
            'country' => $cart->country,
            'coupon' => $coupon,
            'items' => $out,
            'count' => count($out),
            'totals' => $sum + ['tax_inclusive' => $inclusive],
            'issues' => array_values(array_unique(array_column($blocking, 'message'))),
            'checkout_ready' => $out !== [] && $blocking === [],
            'expires_at' => $cart->expires_at?->toIso8601String(),
        ];
    }

    /** @param  array<string, mixed>  $item  @return array<string, mixed> */
    public function quoteFor(array $item, string $currency, ?string $country, ?string $code, ?string $organizationId, ?string $cartId = null, ?string $itemId = null): array
    {
        if (($item['kind'] ?? 'service') !== 'service') {
            $quote = $this->domains->quote((string) $item['domain'], match ($item['kind']) {
                'domain_transfer' => 'transfer', 'domain_renew' => 'renew', default => 'register'
            }, (int) $item['years'], $currency, $country);
            if ($quote['orderable'] && $item['kind'] === 'domain_transfer' && empty(($item['config'] ?? [])['auth_code_enc'])) {
                $quote['issues'][] = ['code' => 'domain.auth_code', 'message' => 'Enter the authorization (EPP) code from your current registrar.'];
                $quote['orderable'] = false;
            }
            if ($quote['orderable'] && ($why = $this->domainConflict((string) $item['domain'], (string) $item['kind'], $organizationId, (int) $item['years']))) {
                $quote['issues'][] = ['code' => 'domain.in_use', 'message' => $why];
                $quote['orderable'] = false;
            }
            if ($item['kind'] === 'domain_register' && $quote['orderable']) {
                $quote['warnings'][] = 'Availability is confirmed with the registry after payment. If the name is taken or is a premium name with a different price, we contact you and refund the domain.';
            }

            return $quote;
        }
        $config = $item['config'] ?? [];
        $quote = $this->quotes->quote([
            'plan_id' => (string) $item['plan_id'], 'cycle' => (string) $item['cycle'], 'currency' => $currency,
            'location' => $config['location'] ?? null, 'options' => (array) ($config['options'] ?? []), 'addons' => (array) ($config['addons'] ?? []),
            'quantity' => (int) ($item['quantity'] ?? 1), 'promo_code' => $code, 'country' => $country, 'organization_id' => $organizationId,
        ]);
        foreach (app(ComputeOrdering::class)->issues($item, $organizationId) as $issue) {
            $quote['issues'][] = $issue;
            $quote['orderable'] = false;
        }
        $requiresDomain = (bool) DB::table('plans as pl')->join('products as p', 'p.id', '=', 'pl.product_id')->where('pl.id', $item['plan_id'])->value('p.requires_domain');
        if ($requiresDomain && empty($item['domain'])) {
            $quote['issues'][] = ['code' => 'domain.required', 'message' => 'Enter the domain name this service is for.'];
            $quote['orderable'] = false;
        }

        return $quote;
    }

    /** Issues that stop the item being ordered (promotion notes never do). @return list<array{code:string, message:string}> */
    public function blocking(array $quote): array
    {
        return array_values(array_filter($quote['issues'], fn ($i) => ! str_starts_with($i['code'], 'promo.')));
    }

    private function domainConflict(string $fqdn, string $kind, ?string $organizationId, int $years = 1): ?string
    {
        if ($kind === 'domain_renew') {
            $d = DB::table('domains as d')->join('tlds as t', 't.id', '=', 'd.tld_id')->where('d.fqdn', $fqdn)->first(['d.*', 't.max_years']);
            if (! $d || $d->organization_id !== $organizationId) {
                return "{$fqdn} is not in your account.";
            }
            if (! in_array($d->status, ['active', 'expiring', 'expired'], true)) {
                return "{$fqdn} cannot be renewed while it is {$d->status}. Contact support.";
            }
            $max = DomainRules::maxRenewYears($d->expires_at ? CarbonImmutable::parse($d->expires_at) : null, (int) $d->max_years);
            if ($years > $max) {
                return $max === 0 ? "{$fqdn} is already registered for the maximum of 10 years." : "{$fqdn} can be renewed for at most {$max} more ".($max === 1 ? 'year' : 'years').' (registries allow 10 years in total).';
            }
            $open = DB::table('order_items as i')->join('orders as o', 'o.id', '=', 'i.order_id')->where(['i.domain' => $fqdn, 'i.kind' => 'domain_renew'])
                ->whereIn('o.status', ['pending', 'awaiting_payment', 'paid', 'processing', 'provisioning'])->whereNotIn('i.status', ['failed', 'cancelled'])->exists();

            return $open ? "A renewal for {$fqdn} is already in progress." : null;
        }
        $owner = DB::table('domains')->where('fqdn', $fqdn)->whereNotIn('status', ['transferred_out'])->value('organization_id');
        if ($owner) {
            return $owner === $organizationId ? "{$fqdn} is already in your account." : "{$fqdn} is already registered with us. If it is yours, contact support.";
        }
        $ordered = DB::table('order_items as i')->join('orders as o', 'o.id', '=', 'i.order_id')->where('i.domain', $fqdn)->where('i.kind', '!=', 'service')
            ->whereIn('o.status', ['pending', 'awaiting_payment', 'paid', 'processing', 'provisioning'])->whereNotIn('i.status', ['failed', 'cancelled'])->exists();

        return $ordered ? "An order for {$fqdn} is already in progress." : null;
    }

    /** @param  array<string, mixed>  $in  @return array<string, mixed> */
    private function normalise(array $in): array
    {
        $kind = $in['kind'] ?? 'service';
        if ($kind === 'service') {
            $config = (array) ($in['config'] ?? []);
            $domain = isset($in['domain']) && $in['domain'] !== '' ? strtolower(trim((string) $in['domain'])) : null;
            if ($domain !== null && ! preg_match('/^(?=.{4,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9-]{2,63})+$/', $domain)) {
                throw ApiException::make('cart.item_invalid', 'Enter a full domain name such as example.com.', 422);
            }

            return ['kind' => 'service', 'plan_id' => (string) ($in['plan_id'] ?? ''), 'cycle' => (string) ($in['cycle'] ?? ''), 'years' => null,
                'quantity' => max(1, min(QuoteCalculator::MAX_QUANTITY, (int) ($in['quantity'] ?? 1))), 'domain' => $domain,
                'config' => array_filter(['location' => $config['location'] ?? null, 'options' => (array) ($config['options'] ?? []), 'addons' => array_values((array) ($config['addons'] ?? [])),
                    'compute' => isset($config['compute']) && is_array($config['compute']) ? [
                        'hostname' => strtolower(trim((string) ($config['compute']['hostname'] ?? ''))), 'os_template_id' => (string) ($config['compute']['os_template_id'] ?? ''),
                        'ssh_key_ids' => array_values(array_unique(array_map('strval', (array) ($config['compute']['ssh_key_ids'] ?? [])))),
                    ] : null], fn ($v, $k) => $k !== 'compute' || $v !== null, ARRAY_FILTER_USE_BOTH)];
        }

        $config = null;
        if ($kind === 'domain_transfer') {
            $code = trim((string) (((array) ($in['config'] ?? []))['auth_code'] ?? ''));
            $enc = ((array) ($in['config'] ?? []))['auth_code_enc'] ?? null; // already encrypted (an existing item being edited)
            if ($code !== '') {
                if (mb_strlen($code) < 4 || mb_strlen($code) > 128 || preg_match('/[\s\x00-\x1f]/', $code)) {
                    throw ApiException::make('cart.item_invalid', 'The authorization (EPP) code looks wrong. Copy it exactly from your current registrar.', 422);
                }
                $enc = Crypt::encryptString($code);
            }
            $config = $enc ? ['auth_code_enc' => $enc] : null;
        }

        return ['kind' => $kind, 'plan_id' => null, 'cycle' => null, 'quantity' => 1, 'years' => max(1, min(10, (int) ($in['years'] ?? 1))),
            'domain' => strtolower(trim((string) ($in['domain'] ?? ''))), 'config' => $config];
    }

    /** @param  array<string, mixed>  $item */
    private function fingerprint(array $item): string
    {
        return md5(json_encode([$item['kind'], $item['plan_id'], $item['cycle'], $item['domain'], $item['years'], $item['config'], $item['quantity']]) ?: '');
    }

    private function touch(Cart $cart): void
    {
        $cart->forceFill(['last_activity_at' => now(), 'reminded_at' => null, 'expires_at' => now()->addDays((int) config('nelsis.orders.cart_ttl_days', 30))])->save();
    }
}
