<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `integration_connections`.
 *
 * @property string $id
 * @property string $provider_id
 * @property string $label
 * @property string $environment
 * @property string|null $api_version
 * @property string|null $base_url
 * @property array<string, string>|null $credentials
 * @property bool $enabled
 * @property string $status
 * @property array<string, bool>|null $capabilities_detected
 * @property CarbonImmutable|null $credentials_updated_at
 * @property CarbonImmutable|null $last_tested_at
 * @property bool|null $last_test_ok
 * @property string|null $last_test_message
 * @property int|null $last_test_ms
 * @property int $consecutive_failures
 * @property string $webhook_token
 * @property string|null $webhook_secret
 * @property string|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read IntegrationProvider $provider
 */
class IntegrationConnection extends Model
{
    use Auditable;

    /** @var list<string> */
    protected array $auditExclude = ['credentials', 'webhook_secret'];

    protected $table = 'integration_connections';

    /** @var list<string> */
    protected $fillable = ['provider_id', 'label', 'environment', 'api_version', 'base_url', 'credentials', 'enabled', 'status', 'capabilities_detected', 'credentials_updated_at', 'last_tested_at', 'last_test_ok', 'last_test_message', 'last_test_ms', 'consecutive_failures', 'webhook_token', 'webhook_secret', 'created_by'];

    /** @var list<string> */
    protected $hidden = ['credentials', 'webhook_secret'];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array', 'webhook_secret' => 'encrypted', 'enabled' => 'boolean', 'capabilities_detected' => 'array', 'credentials_updated_at' => 'immutable_datetime', 'last_tested_at' => 'immutable_datetime', 'last_test_ok' => 'boolean', 'last_test_ms' => 'integer', 'consecutive_failures' => 'integer'];
    }

    /** @return BelongsTo<IntegrationProvider, $this> */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(IntegrationProvider::class, 'provider_id');
    }
}
