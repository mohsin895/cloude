<?php

declare(strict_types=1);

namespace App\Modules\Domains\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `dns_records`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $dns_zone_id
 * @property string $type
 * @property string $name
 * @property string $content
 * @property int $ttl
 * @property int|null $priority
 */
class DnsRecord extends Model
{
    protected $table = 'dns_records';

    /** @var list<string> */
    protected $fillable = ['dns_zone_id', 'type', 'name', 'content', 'ttl', 'priority'];

    protected function casts(): array
    {
        return [
            'ttl' => 'integer',
            'priority' => 'integer',
        ];
    }

    /** @return BelongsTo<DnsZone, $this> */
    public function dnsZone(): BelongsTo
    {
        return $this->belongsTo(DnsZone::class, 'dns_zone_id');
    }
}
