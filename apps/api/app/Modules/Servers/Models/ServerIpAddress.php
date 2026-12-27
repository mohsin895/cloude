<?php

declare(strict_types=1);

namespace App\Modules\Servers\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `server_ip_addresses`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $server_id
 * @property string $address
 * @property int $version
 * @property bool $is_primary
 * @property string|null $rdns
 */
class ServerIpAddress extends Model
{
    protected $table = 'server_ip_addresses';

    /** @var list<string> */
    protected $fillable = ['server_id', 'address', 'version', 'is_primary', 'rdns'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'is_primary' => 'boolean',
        ];
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'server_id');
    }
}
