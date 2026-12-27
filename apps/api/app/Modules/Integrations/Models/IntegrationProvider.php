<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `integration_providers`.
 *
 * @property string $id
 * @property string $slug
 * @property string $name
 * @property string $category
 * @property string|null $description
 * @property string|null $website
 * @property string|null $docs_url
 * @property array<string, mixed> $auth
 * @property string|null $base_url
 * @property list<array<string, string>> $versions
 * @property string|null $default_version
 * @property array<string, mixed>|null $health
 * @property array<string, array<string, string>>|null $probes
 * @property list<string> $capabilities
 * @property array<string, mixed>|null $webhook
 * @property array<string, mixed>|null $linked
 * @property bool $enabled
 * @property bool $is_custom
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class IntegrationProvider extends Model
{
    use Auditable;

    protected $table = 'integration_providers';

    /** @var list<string> */
    protected $fillable = ['slug', 'name', 'category', 'description', 'website', 'docs_url', 'auth', 'base_url', 'versions', 'default_version', 'health', 'probes', 'capabilities', 'webhook', 'linked', 'enabled', 'is_custom'];

    /** @var list<string> */
    protected $hidden = [];

    protected function casts(): array
    {
        return ['auth' => 'array', 'versions' => 'array', 'health' => 'array', 'probes' => 'array', 'capabilities' => 'array', 'webhook' => 'array', 'linked' => 'array', 'enabled' => 'boolean', 'is_custom' => 'boolean'];
    }

    /** @return HasMany<IntegrationConnection, $this> */
    public function connections(): HasMany
    {
        return $this->hasMany(IntegrationConnection::class, 'provider_id');
    }
}
