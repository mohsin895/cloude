<?php

declare(strict_types=1);

namespace App\Modules\Compute\Models;

use App\Core\Database\Model;

/**
 * Table `compute_profiles`: how a catalogue plan is built at a provider (provider plan/server type/template,
 * resources, GPU). A plan with an active profile is provisioned by the compute control plane; any other
 * plan stays a staff task.
 *
 * @property string $id
 * @property string $plan_id
 * @property string $provider_account_id
 * @property string|null $location_id
 * @property string $kind
 * @property array<string, mixed> $spec
 * @property bool $active
 */
class ComputeProfile extends Model
{
    protected $table = 'compute_profiles';

    /** @var list<string> */
    protected $fillable = ['plan_id', 'provider_account_id', 'location_id', 'kind', 'spec', 'active'];

    protected function casts(): array
    {
        return ['spec' => 'array', 'active' => 'boolean'];
    }
}
