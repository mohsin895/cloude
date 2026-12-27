<?php

declare(strict_types=1);

namespace App\Modules\Payments\Services;

use App\Modules\Payments\Models\PaymentGateway;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs a provider's read-only health call and keeps the result on the gateway. A gateway that fails several
 * checks in a row is marked "down" and drops off the checkout (customers see the other methods); the next
 * successful check puts it back by itself. Staff see the state and the reason in the payment methods console.
 */
final class GatewayHealth
{
    public function __construct(private readonly GatewayRegistry $gateways) {}

    /** @return array{ok:bool, detail:string, status:string} */
    public function check(PaymentGateway $gateway): array
    {
        $provider = $this->gateways->provider($gateway);
        if (! $provider) {
            return ['ok' => true, 'detail' => 'This method has no provider to check.', 'status' => 'ok'];
        }
        try {
            $started = microtime(true);
            $result = $provider->health($gateway);
            $detail = $result['detail'].' ('.round((microtime(true) - $started) * 1000).' ms)';
            $ok = $result['ok'];
        } catch (Throwable $e) {
            Log::warning('payment.health_failed', ['gateway' => $gateway->code, 'error' => $e->getMessage()]);
            $ok = false;
            $detail = 'The provider could not be reached.';
        }
        $failures = $ok ? 0 : $gateway->health_failures + 1;
        $status = $ok ? 'ok' : ($failures >= (int) config('nelsis.payments.health_failures_before_down', 3) ? 'down' : 'degraded');
        $gateway->forceFill(['health_status' => $status, 'health_failures' => $failures, 'health_checked_at' => now(), 'health_detail' => Str::limit($detail, 480, '')])->saveQuietly();

        return ['ok' => $ok, 'detail' => $detail, 'status' => $status];
    }

    /** Checks every enabled online gateway. @return array<string, array{ok:bool, detail:string, status:string}> */
    public function checkAll(): array
    {
        $out = [];
        foreach (PaymentGateway::query()->where('enabled', true)->orderBy('sort')->get() as $g) {
            if ($this->gateways->provider($g)) {
                $out[$g->code] = $this->check($g);
            }
        }

        return $out;
    }
}
