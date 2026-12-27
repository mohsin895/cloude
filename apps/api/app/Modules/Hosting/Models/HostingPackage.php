<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `hosting_packages`: the panel package a catalogue plan provisions, and its limits.
 *
 * @property string $id
 * @property string $plan_id
 * @property string $panel
 * @property string $package_name
 * @property bool $reseller
 * @property array<string, int|null> $limits
 * @property list<string>|null $server_ids
 * @property bool $active
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class HostingPackage extends Model
{
    protected $table = 'hosting_packages';

    /** @var list<string> */
    protected $fillable = ['plan_id', 'panel', 'package_name', 'reseller', 'limits', 'server_ids', 'active'];

    protected function casts(): array
    {
        return ['reseller' => 'boolean', 'limits' => 'array', 'server_ids' => 'array', 'active' => 'boolean'];
    }
}
