<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Models;

use App\Core\Database\Model;
use App\Modules\Provisioning\Models\Service;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `hosting_accounts`. `status` is what the control panel last confirmed (or `unmanaged` for an
 * account with no panel server, such as labelled demo data).
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string|null $service_id
 * @property string|null $organization_id
 * @property string|null $hosting_server_id
 * @property string|null $hosting_package_id
 * @property string|null $parent_account_id
 * @property string|null $panel
 * @property string $status
 * @property bool $is_reseller
 * @property string $panel_username
 * @property string $primary_domain
 * @property string|null $server_ref
 * @property string|null $package_ref
 * @property string|null $contact_email
 * @property int|null $disk_limit_mb
 * @property int|null $bandwidth_limit_mb
 * @property array<string, int|null>|null $limits
 * @property array<array-key, mixed>|null $usage
 * @property CarbonImmutable|null $usage_synced_at
 * @property string|null $status_message
 * @property CarbonImmutable|null $panel_confirmed_at
 * @property CarbonImmutable|null $suspended_at
 * @property CarbonImmutable|null $terminated_at
 */
class HostingAccount extends Model
{
    protected $table = 'hosting_accounts';

    /** @var list<string> */
    protected $fillable = ['service_id', 'organization_id', 'hosting_server_id', 'hosting_package_id', 'parent_account_id', 'panel', 'status', 'is_reseller',
        'panel_username', 'primary_domain', 'server_ref', 'package_ref', 'contact_email', 'disk_limit_mb', 'bandwidth_limit_mb', 'limits', 'usage', 'usage_synced_at',
        'status_message', 'panel_confirmed_at', 'suspended_at', 'terminated_at'];

    protected function casts(): array
    {
        return [
            'disk_limit_mb' => 'integer', 'bandwidth_limit_mb' => 'integer', 'is_reseller' => 'boolean', 'limits' => 'array', 'usage' => 'array',
            'usage_synced_at' => 'immutable_datetime', 'panel_confirmed_at' => 'immutable_datetime', 'suspended_at' => 'immutable_datetime', 'terminated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Service, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_id');
    }

    /** @return BelongsTo<HostingServer, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(HostingServer::class, 'hosting_server_id');
    }

    public function managed(): bool
    {
        return $this->hosting_server_id !== null && $this->status !== 'unmanaged';
    }
}
