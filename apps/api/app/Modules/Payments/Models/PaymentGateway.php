<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `payment_gateways`.
 *
 * @property string $id
 * @property string|null $description
 * @property string|null $instructions
 * @property bool $test_mode
 * @property int $payment_window_hours
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $code
 * @property string $name
 * @property string $driver
 * @property bool $enabled
 * @property bool $supports_refunds
 * @property bool $supports_tokenization
 * @property array<array-key, mixed> $currencies
 * @property array<array-key, mixed>|null $config
 * @property int $sort
 * @property CarbonImmutable|null $integration_verified_at
 * @property CarbonImmutable|null $live_enabled_at
 * @property string $health_status
 * @property CarbonImmutable|null $health_checked_at
 * @property string|null $health_detail
 * @property int $health_failures
 */
class PaymentGateway extends Model
{
    use Auditable;

    protected $table = 'payment_gateways';

    /** @var list<string> */
    protected $fillable = ['code', 'name', 'driver', 'enabled', 'supports_refunds', 'supports_tokenization', 'currencies', 'config', 'sort', 'description', 'instructions', 'test_mode', 'payment_window_hours',
        'integration_verified_at', 'live_enabled_at', 'health_status', 'health_checked_at', 'health_detail', 'health_failures'];

    /** @var list<string> */
    protected $hidden = ['config'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'supports_refunds' => 'boolean',
            'supports_tokenization' => 'boolean',
            'currencies' => 'array',
            'config' => 'encrypted:array',
            'sort' => 'integer',
            'test_mode' => 'boolean',
            'payment_window_hours' => 'integer',
            'integration_verified_at' => 'immutable_datetime',
            'live_enabled_at' => 'immutable_datetime',
            'health_checked_at' => 'immutable_datetime',
            'health_failures' => 'integer',
        ];
    }

    /** 'sandbox' or 'live': which of the two credential sets is in use. */
    public function mode(): string
    {
        return $this->test_mode ? 'sandbox' : 'live';
    }

    /**
     * Credentials for a mode (default: the active one). Stored as {"sandbox": {...}, "live": {...}} so the two
     * sets can never be mixed up; a flat config from before Phase 13 counts as the active mode's set.
     *
     * @return array<string, mixed>
     */
    public function credentials(?string $mode = null): array
    {
        $c = (array) $this->config;
        $mode ??= $this->mode();
        if (array_key_exists('sandbox', $c) || array_key_exists('live', $c)) {
            return (array) ($c[$mode] ?? []);
        }

        return $mode === $this->mode() ? $c : [];
    }

    /** The whole config in the two-set shape (a flat legacy config is filed under the active mode). @return array{sandbox?: array<string, mixed>, live?: array<string, mixed>} */
    public function nestedConfig(): array
    {
        $c = (array) $this->config;
        if (array_key_exists('sandbox', $c) || array_key_exists('live', $c)) {
            return $c;
        }

        return $c === [] ? [] : [$this->mode() => $c];
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'payment_gateway_id');
    }

    /** @return HasMany<GatewayWebhookEvent, $this> */
    public function gatewayWebhookEvents(): HasMany
    {
        return $this->hasMany(GatewayWebhookEvent::class, 'payment_gateway_id');
    }

    /** @return HasMany<ReconciliationRun, $this> */
    public function reconciliationRuns(): HasMany
    {
        return $this->hasMany(ReconciliationRun::class, 'payment_gateway_id');
    }
}
