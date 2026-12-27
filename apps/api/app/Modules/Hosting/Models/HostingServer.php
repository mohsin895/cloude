<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `hosting_servers`. A control panel server. Credentials and the webhook secret are encrypted at
 * rest and never serialised.
 *
 * @property string $id
 * @property string $name
 * @property string $panel
 * @property string $hostname
 * @property int $port
 * @property string $username
 * @property string $credentials
 * @property bool $verify_tls
 * @property string|null $location_id
 * @property string|null $shared_ip
 * @property list<string>|null $nameservers
 * @property int|null $max_accounts
 * @property string $status
 * @property array<string, mixed>|null $panel_info
 * @property CarbonImmutable|null $last_checked_at
 * @property bool|null $last_check_ok
 * @property string|null $last_check_message
 * @property string $webhook_secret
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class HostingServer extends Model
{
    protected $table = 'hosting_servers';

    /** @var list<string> */
    protected $fillable = ['name', 'panel', 'hostname', 'port', 'username', 'credentials', 'verify_tls', 'location_id', 'shared_ip', 'nameservers', 'max_accounts',
        'status', 'panel_info', 'last_checked_at', 'last_check_ok', 'last_check_message', 'webhook_secret'];

    /** @var list<string> */
    protected $hidden = ['credentials', 'webhook_secret'];

    protected function casts(): array
    {
        return [
            'port' => 'integer', 'credentials' => 'encrypted', 'webhook_secret' => 'encrypted', 'verify_tls' => 'boolean', 'nameservers' => 'array',
            'max_accounts' => 'integer', 'panel_info' => 'array', 'last_checked_at' => 'immutable_datetime', 'last_check_ok' => 'boolean',
        ];
    }

    public function baseUrl(): string
    {
        $scheme = config('nelsis.hosting.scheme') === 'http' && ! app()->isProduction() ? 'http' : 'https';

        return $scheme.'://'.$this->hostname.':'.$this->port;
    }
}
