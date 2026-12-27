<?php

declare(strict_types=1);

namespace App\Modules\Orders\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Companies\Models\OrganizationMember;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Cart;
use App\Modules\Orders\Models\CartItem;
use App\Modules\Orders\Services\CartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The shopping cart. Guests send the token they were given in X-Cart-Token; signed-in customers use
 * their account cart (and may name the organisation they buy for in X-Organization-Id, which changes
 * contract prices and per-customer promotion limits).
 */
final class CartController
{
    public function __construct(private readonly CartService $carts) {}

    public function show(Request $request): JsonResponse
    {
        [$cart] = $this->carts->resolve($this->user($request), $this->token($request));

        return ApiResponse::ok($this->carts->price($cart, $this->org($request)), ['countries' => self::countries()]);
    }

    /** Countries a billing address can be in (staff-maintained sanctions list excluded). @return list<array{code:string, name:string}> */
    public static function countries(): array
    {
        return Cache::remember('nelsis:billing-countries', 3600, fn () => DB::table('countries')->where('sanctioned', false)
            ->orderBy('name')->get(['code', 'name'])->map(fn ($c): array => ['code' => (string) $c->code, 'name' => (string) $c->name])->all());
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'currency' => ['sometimes', 'string', 'size:3'],
            'coupon_code' => ['sometimes', 'nullable', 'string', 'max:64'],
            'country' => ['sometimes', 'nullable', 'string', 'size:2', Rule::exists('countries', 'code')],
        ]);
        [$cart, $token] = $this->carts->resolve($this->user($request), $this->token($request), true);
        $this->carts->settings($cart, $data);

        return $this->respond($cart, $token, $request);
    }

    public function add(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(['service', 'domain_register', 'domain_transfer', 'domain_renew'])],
            'plan_id' => ['required_if:kind,service', 'nullable', 'string', 'size:26'],
            'cycle' => ['required_if:kind,service', 'nullable', 'string', 'max:16'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'config' => ['sometimes', 'array'],
            'config.location' => ['nullable', 'string', 'max:32'],
            'config.auth_code' => ['sometimes', 'nullable', 'string', 'max:128'],
            'config.options' => ['sometimes', 'array'],
            'config.addons' => ['sometimes', 'array', 'max:20'],
            'config.addons.*.slug' => ['required', 'string', 'max:64'],
            'config.addons.*.quantity' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'config.compute' => ['sometimes', 'nullable', 'array'],
            'config.compute.hostname' => ['nullable', 'string', 'max:63'],
            'config.compute.os_template_id' => ['nullable', 'string', 'size:26'],
            'config.compute.ssh_key_ids' => ['sometimes', 'array', 'max:10'],
            'config.compute.ssh_key_ids.*' => ['string', 'size:26'],
            'domain' => ['required_unless:kind,service', 'nullable', 'string', 'max:253'],
            'years' => ['required_unless:kind,service', 'nullable', 'integer', 'min:1', 'max:10'],
            'currency' => ['sometimes', 'string', 'size:3'],
        ]);
        [$cart, $token] = $this->carts->resolve($this->user($request), $this->token($request), true);
        if (isset($data['currency']) && $cart->items()->count() === 0) {
            $this->carts->settings($cart, ['currency' => $data['currency']]);
        }
        $item = $this->carts->add($cart, $data, $this->org($request));

        return $this->respond($cart, $token, $request, 201, ['added' => $item->id]);
    }

    public function updateItem(Request $request, string $item): JsonResponse
    {
        $data = $request->validate([
            'cycle' => ['sometimes', 'string', 'max:16'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'config' => ['sometimes', 'array'],
            'config.auth_code' => ['sometimes', 'nullable', 'string', 'max:128'],
            'config.compute' => ['sometimes', 'nullable', 'array'],
            'config.compute.hostname' => ['nullable', 'string', 'max:63'],
            'config.compute.os_template_id' => ['nullable', 'string', 'size:26'],
            'config.compute.ssh_key_ids' => ['sometimes', 'array', 'max:10'],
            'config.compute.ssh_key_ids.*' => ['string', 'size:26'],
            'domain' => ['sometimes', 'nullable', 'string', 'max:253'],
            'years' => ['sometimes', 'integer', 'min:1', 'max:10'],
        ]);
        [$cart, $row] = $this->find($request, $item);
        $this->carts->update($cart, $row, $data, $this->org($request));

        return $this->respond($cart, null, $request);
    }

    public function removeItem(Request $request, string $item): JsonResponse
    {
        [$cart, $row] = $this->find($request, $item);
        $row->delete();
        $cart->forceFill(['last_activity_at' => now()])->save();

        return $this->respond($cart, null, $request);
    }

    /** After sign-in: merge the guest cart into the account cart. */
    public function claim(Request $request): JsonResponse
    {
        $user = $this->user($request) ?? throw ApiException::make('auth.required', 'Sign in first.', 401);
        $token = $this->token($request);
        $cart = $token ? $this->carts->claim($user, $token) : $this->carts->resolve($user, null, true)[0];

        return ApiResponse::ok($this->carts->price($cart, $this->org($request)));
    }

    private function respond(Cart $cart, ?string $token, Request $request, int $status = 200, array $meta = []): JsonResponse
    {
        $data = $this->carts->price($cart->refresh(), $this->org($request));
        // the encrypted transfer code never leaves the server, not even as ciphertext
        $data['items'] = array_map(function (array $i) {
            $cfg = (array) $i['config'];
            $i['has_auth_code'] = isset($cfg['auth_code_enc']);
            unset($cfg['auth_code_enc']);
            $i['config'] = $cfg ?: (object) [];

            return $i;
        }, $data['items']);
        $meta += $token ? ['cart_token' => $token] : [];

        return $status === 201 ? ApiResponse::created($data, $meta) : ApiResponse::ok($data, $meta);
    }

    /** @return array{0: Cart, 1: CartItem} */
    private function find(Request $request, string $item): array
    {
        [$cart] = $this->carts->resolve($this->user($request), $this->token($request));
        $row = $cart->exists && preg_match('/^[0-9a-z]{26}$/', $item) ? $cart->items()->whereKey($item)->first() : null;

        return [$cart, $row ?? throw ApiException::make('cart.item_not_found', 'That item is not in your cart.', 404)];
    }

    private function user(Request $request): ?User
    {
        $user = $request->user('sanctum');

        return $user instanceof User ? $user : null;
    }

    private function token(Request $request): ?string
    {
        $t = (string) $request->header('X-Cart-Token', '');

        return preg_match('/^[A-Za-z0-9]{48}$/', $t) ? $t : null;
    }

    private function org(Request $request): ?string
    {
        $user = $this->user($request);
        $org = (string) $request->header('X-Organization-Id', '');
        if (! $user || ! preg_match('/^[0-9a-z]{26}$/', $org)) {
            return null;
        }

        return OrganizationMember::query()->where(['organization_id' => $org, 'user_id' => $user->id])->exists() ? $org : null;
    }
}
