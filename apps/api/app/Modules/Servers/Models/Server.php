<?php

declare(strict_types=1);

namespace App\Modules\Servers\Models;

use App\Core\Database\Model;
use App\Modules\Provisioning\Models\Service;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `servers`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $service_id
 * @property string $hostname
 * @property string|null $os_template_id
 * @property string $virtualization
 * @property int $vcpu
 * @property int $ram_mb
 * @property int $disk_gb
 * @property string $power_state
 * @property bool $console_available
 * @property CarbonImmutable|null $root_password_delivered_at
 * @property string $organization_id
 * @property string|null $provider_account_id
 * @property string|null $location_id
 * @property string|null $compute_profile_id
 * @property string $kind
 * @property bool $managed
 * @property string $status
 * @property string|null $previous_status
 * @property string|null $provider_ref
 * @property string|null $provider_node
 * @property string|null $status_message
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $power_synced_at
 * @property CarbonImmutable|null $terminated_at
 * @property int|null $bandwidth_limit_gb
 * @property array<string, mixed>|null $provider_info
 * @property string|null $firewall_id
 * @property string|null $agent_token_hash
 * @property CarbonImmutable|null $agent_seen_at
 */
class Server extends Model
{
    protected $table = 'servers';

    /** @var list<string> */
    protected $fillable = ['service_id', 'hostname', 'os_template_id', 'virtualization', 'vcpu', 'ram_mb', 'disk_gb', 'power_state', 'console_available', 'root_password_delivered_at',
        'organization_id', 'provider_account_id', 'location_id', 'compute_profile_id', 'kind', 'managed', 'status', 'previous_status', 'provider_ref', 'provider_node', 'status_message',
        'confirmed_at', 'power_synced_at', 'terminated_at', 'bandwidth_limit_gb', 'provider_info', 'firewall_id', 'agent_token_hash', 'agent_seen_at'];

    /** @var list<string> */
    protected $hidden = ['agent_token_hash'];

    protected function casts(): array
    {
        return [
            'vcpu' => 'integer',
            'ram_mb' => 'integer',
            'disk_gb' => 'integer',
            'console_available' => 'boolean',
            'root_password_delivered_at' => 'immutable_datetime', 'managed' => 'boolean', 'confirmed_at' => 'immutable_datetime', 'power_synced_at' => 'immutable_datetime',
            'terminated_at' => 'immutable_datetime', 'agent_seen_at' => 'immutable_datetime', 'provider_info' => 'array', 'bandwidth_limit_gb' => 'integer',
        ];
    }

    /** @return BelongsTo<Service, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_id');
    }

    /** @return BelongsTo<OsTemplate, $this> */
    public function osTemplate(): BelongsTo
    {
        return $this->belongsTo(OsTemplate::class, 'os_template_id');
    }

    /** @return HasMany<ServerIpAddress, $this> */
    public function ipAddresses(): HasMany
    {
        return $this->hasMany(ServerIpAddress::class, 'server_id');
    }
}
