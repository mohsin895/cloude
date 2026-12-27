<?php

declare(strict_types=1);

namespace App\Modules\Compute\Models;

use App\Core\Database\Model;

/**
 * Table `compute_ssh_keys`: an organisation's public keys. Only public keys are ever stored.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string $fingerprint
 * @property string $algorithm
 * @property string $public_key
 */
class ComputeSshKey extends Model
{
    protected $table = 'compute_ssh_keys';

    /** @var list<string> */
    protected $fillable = ['organization_id', 'name', 'fingerprint', 'algorithm', 'public_key'];
}
