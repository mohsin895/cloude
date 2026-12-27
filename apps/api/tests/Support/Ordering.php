<?php

declare(strict_types=1);

/*
 * Helpers for the ordering tests (Phase 07). Plain functions, prefixed to avoid clashing with helpers
 * declared in other test files.
 */

use App\Modules\Companies\Models\Organization;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

const ORD_SITE = ['X-Site-Key' => 'test-site-key'];

function ordPlan(string $product, string $plan): string
{
    return (string) DB::table('plans as pl')->join('products as p', 'p.id', '=', 'pl.product_id')->where(['p.slug' => $product, 'pl.slug' => $plan])->value('pl.id');
}

/** A VPS-2, monthly, Singapore, default options. */
function ordVps(array $extra = []): array
{
    return array_merge(['kind' => 'service', 'plan_id' => ordPlan('vps', 'vps-2'), 'cycle' => 'monthly', 'config' => ['location' => 'sin']], $extra);
}

/** Customer with an organisation, a verified email and a session. @return array{user: User, org: Organization, h: array<string, string>} */
function ordCustomer(): array
{
    [$user, $org] = test()->owner();
    $user->forceFill(['email_verified_at' => now()])->save();
    $token = test()->signIn($user);

    return ['user' => $user, 'org' => $org, 'h' => test()->bearer($token, ORD_SITE + ['X-Organization-Id' => $org->id]), 'token' => $token];
}

/** Fresh headers for the same customer (auth guards are reset between "requests"). */
function ordH(array $c, array $extra = []): array
{
    return test()->bearer($c['token'], ORD_SITE + ['X-Organization-Id' => $c['org']->id] + $extra);
}

function ordCheckoutBody(int $expected, array $extra = []): array
{
    return array_replace_recursive([
        'contact' => ['name' => 'Karim Rahman', 'email' => 'karim@example.com', 'phone' => '+880 1711 000000'],
        'company' => ['name' => 'Rahman Traders Ltd', 'tax_id' => 'BIN-123'],
        'billing_address' => ['line1' => 'House 1, Road 2', 'city' => 'Dhaka', 'postal_code' => '1212', 'country' => 'BD'],
        'payment_method' => 'sandbox', 'expected_total_minor' => $expected, 'accept_terms' => true,
    ], $extra);
}

/** Add items, then check out. @return TestResponse */
function ordPlace(array $c, array $items = [], array $extra = [], ?string $key = null): TestResponse
{
    foreach ($items ?: [ordVps()] as $item) {
        test()->postJson(api('cart/items'), $item, ordH($c))->assertCreated();
    }
    test()->patchJson(api('cart'), ['country' => 'BD'], ordH($c))->assertOk();
    $total = (int) test()->getJson(api('cart'), ordH($c))->json('data.totals.due_today_minor');

    return test()->postJson(api("organizations/{$c['org']->id}/checkout"), ordCheckoutBody($total, $extra), ordH($c, ['Idempotency-Key' => $key ?? Str::random(32)]));
}

function ordPay(array $c, string $orderId, string $method = 'sandbox'): TestResponse
{
    return test()->postJson(api("organizations/{$c['org']->id}/orders/{$orderId}/payments"), ['method' => $method, 'return_url' => rtrim((string) config('nelsis.portal_url'), '/').'/account/orders/'.$orderId.'/return'],
        ordH($c, ['Idempotency-Key' => Str::random(32)]));
}

/** Plays the tester on the sandbox payment page. */
function ordSandbox(string $redirectUrl, string $outcome): TestResponse
{
    $token = basename(parse_url($redirectUrl, PHP_URL_PATH) ?: '');

    return test()->postJson(api("payments/sandbox/{$token}"), ['outcome' => $outcome], ORD_SITE);
}

function ordCheck(array $c, string $orderId, string $paymentId, array $params = []): TestResponse
{
    return test()->postJson(api("organizations/{$c['org']->id}/orders/{$orderId}/payments/{$paymentId}/check"), ['params' => $params], ordH($c));
}

function ordStaff(string $role): array
{
    app('auth')->forgetGuards();
    $staff = test()->staff($role);

    return ['staff' => $staff, 'h' => test()->bearer(test()->staffToken($staff))];
}

/** Guest headers: forget any signed-in guard first (tests share one application between requests). */
function ordGuest(array $extra = []): array
{
    app('auth')->forgetGuards();

    return ORD_SITE + $extra;
}
