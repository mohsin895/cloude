<?php

declare(strict_types=1);

use App\Modules\Payments\Models\PaymentGateway;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;

/** Helpers for the payment gateway suites. Nothing here talks to a real provider: every call is faked. */
function gwNoLimits(): void
{
    foreach (['auth', 'cart', 'checkout', 'payments', 'payment-notifications'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }
}

/** Turns a gateway on in sandbox mode with the given credentials for that mode. */
function gwEnable(string $code, array $sandbox, array $extra = []): PaymentGateway
{
    $g = PaymentGateway::query()->where('code', $code)->firstOrFail();
    $g->forceFill(['enabled' => true, 'test_mode' => true, 'config' => ['sandbox' => $sandbox], 'health_status' => 'unknown', 'health_failures' => 0] + $extra)->save();

    return $g->refresh();
}

/** A Stripe webhook request with a correct (or deliberately wrong) signature. */
function stripeEvent(array $event, string $secret = 'whsec_test', ?int $timestamp = null, bool $tamper = false): TestResponse
{
    $body = (string) json_encode($event);
    $t = $timestamp ?? time();
    $sig = hash_hmac('sha256', $t.'.'.($tamper ? $body.' ' : $body), $secret);

    return test()->call('POST', api('payments/notifications/stripe'), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t={$t},v1={$sig}"], $body);
}

/** Replaces every earlier Http::fake() stub (Laravel keeps the first matching stub, so a second fake() would not override). */
function gwFake(array $stubs): void
{
    $factory = new Factory;
    Http::swap($factory);
    $factory->fake($stubs);
}
