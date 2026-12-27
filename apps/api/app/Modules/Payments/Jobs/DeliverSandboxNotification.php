<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Modules\Payments\Gateways\SandboxGateway;
use App\Modules\Payments\Models\SandboxPaymentSession;
use App\Modules\Payments\Services\PaymentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Delivers the sandbox's signed notification the way a provider would, through the same handler as
 * real notifications (signature check, event de-duplication, provider query).
 */
final class DeliverSandboxNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public readonly string $token)
    {
        $this->onQueue('webhooks');
    }

    public function handle(PaymentService $payments): void
    {
        $s = SandboxPaymentSession::query()->with('payment')->find($this->token);
        if (! $s || ! SandboxGateway::enabled()) {
            return;
        }
        $body = (string) json_encode(['event_id' => 'sbx_'.$s->token.'_'.$s->status, 'reference' => $s->payment?->reference, 'status' => $s->status, 'timestamp' => time()]);
        $request = Request::create('/api/v1/payments/notifications/sandbox', 'POST', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SANDBOX_SIGNATURE' => SandboxGateway::sign($body)], content: $body);
        $payments->notification('sandbox', $request);
    }
}
