<?php

declare(strict_types=1);

namespace App\Modules\Providers\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `provider_accounts`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $provider_id
 * @property string $label
 * @property string|null $endpoint
 * @property array<array-key, mixed>|null $credentials
 * @property array<array-key, mixed>|null $capabilities
 * @property string $status
 * @property CarbonImmutable|null $last_health_at
 * @property string|null $last_health_message
 * @property bool $verify_tls
 * @property array<string, mixed>|null $settings
 * @property bool|null $last_check_ok
 * @property int $requests_per_minute
 * @property CarbonImmutable|null $rate_limited_until
 * @property Provider|null $provider
 */
class ProviderAccount extends Model
{
    use Auditable;

    protected $table = 'provider_accounts';

    /** @var list<string> */
    protected $fillable = ['provider_id', 'label', 'endpoint', 'credentials', 'capabilities', 'status', 'last_health_at', 'last_health_message',
        'verify_tls', 'settings', 'last_check_ok', 'requests_per_minute', 'rate_limited_until'];

    /** @var list<string> */
    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'capabilities' => 'array',
            'last_health_at' => 'immutable_datetime', 'verify_tls' => 'boolean', 'settings' => 'array', 'last_check_ok' => 'boolean',
            'requests_per_minute' => 'integer', 'rate_limited_until' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Provider, $this> */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(Provider::class, 'provider_id');
    }
}
