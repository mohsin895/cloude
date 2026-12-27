<?php

declare(strict_types=1);

namespace App\Modules\Compute\Models;

use App\Core\Database\Model;

/**
 * Table `compute_firewalls`: a named, validated rule set owned by an organisation.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property list<array<string, mixed>> $rules
 */
class ComputeFirewall extends Model
{
    protected $table = 'compute_firewalls';

    /** @var list<string> */
    protected $fillable = ['organization_id', 'name', 'rules'];

    protected function casts(): array
    {
        return ['rules' => 'array'];
    }
}
