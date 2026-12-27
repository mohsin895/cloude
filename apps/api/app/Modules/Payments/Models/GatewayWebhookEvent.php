<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `gateway_webhook_events`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $payment_gateway_id
 * @property string $event_id
 * @property bool $signature_valid
 * @property array<array-key, mixed> $payload
 * @property CarbonImmutable $received_at
 * @property CarbonImmutable|null $processed_at
 * @property string|null $processing_error
 * @property string|null $event_type
 * @property string|null $payment_id
 * @property bool|null $livemode
 */
class GatewayWebhookEvent extends Model
{
    protected $table = 'gateway_webhook_events';

    /** @var list<string> */
    protected $fillable = ['payment_gateway_id', 'event_id', 'signature_valid', 'payload', 'received_at', 'processed_at', 'processing_error', 'event_type', 'payment_id', 'livemode'];

    protected function casts(): array
    {
        return [
            'signature_valid' => 'boolean',
            'livemode' => 'boolean',
            'payload' => 'array',
            'received_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<PaymentGateway, $this> */
    public function paymentGateway(): BelongsTo
    {
        return $this->belongsTo(PaymentGateway::class, 'payment_gateway_id');
    }
}
