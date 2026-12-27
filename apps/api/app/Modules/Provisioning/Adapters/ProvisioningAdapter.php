<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Adapters;

use App\Modules\Provisioning\Models\ProvisioningJob;
use App\Modules\Provisioning\Models\Service;

/**
 * Creates a service at a provider. An adapter is added per provider once its API is contracted and
 * documented. Until then every plan provisions through ManualAdapter: the job waits for staff.
 */
interface ProvisioningAdapter
{
    /** @return array{status:'succeeded'|'failed'|'manual'|'pending', provider_ref?:?string, message?:?string, operation_id?:?string} */
    public function create(Service $service, ProvisioningJob $job): array;
}
