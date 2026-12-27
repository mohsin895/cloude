<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Services;

use App\Core\Outbox\OutboxEventPublished;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * Listens to the transactional outbox and fans events out to webhook endpoints. Order events already existed; invoice and ticket
 * events are recorded by model observers (see AppServiceProvider). Payloads carry identifiers, numbers, status and money as
 * decimal strings with a currency, nothing else about the customer.
 */
final class PublishWebhookEvents
{
    public function __construct(private readonly WebhookDispatcher $dispatcher) {}

    public function handle(OutboxEventPublished $event): void
    {
        if (! array_key_exists($event->type, WebhookEvents::all())) {
            return;
        }
        $p = $event->payload;
        $org = $p['organization_id'] ?? null;
        $data = $p;
        if ($event->aggregateType === 'orders') {
            $o = DB::table('orders')->where('id', $event->aggregateId)->first(['organization_id', 'total', 'currency']);
            $org = $o?->organization_id;
            $data = ['order_id' => $p['order_id'] ?? $event->aggregateId, 'number' => $p['number'] ?? null, 'status' => $p['to'] ?? null, 'previous_status' => $p['from'] ?? null, 'total' => $o ? self::decimal((string) $o->total) : null, 'currency' => $o?->currency];
        }
        unset($data['organization_id']);
        $this->dispatcher->publish($event->id, $event->type, $org, $data);
    }

    /** Money stays a decimal string: no float conversion, at least two decimals. */
    public static function decimal(string $value): string
    {
        $b = BigDecimal::of($value)->stripTrailingZeros();

        return (string) ($b->getScale() < 2 ? $b->toScale(2) : $b);
    }
}
