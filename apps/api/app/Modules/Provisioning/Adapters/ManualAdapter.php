<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Adapters;

use App\Modules\Provisioning\Models\ProvisioningJob;
use App\Modules\Provisioning\Models\Service;

/** No automation: the job stays queued and appears in the admin console for staff to set up and complete. */
final class ManualAdapter implements ProvisioningAdapter
{
    public function create(Service $service, ProvisioningJob $job): array
    {
        return ['status' => 'manual', 'message' => 'Waiting for our team to set this up.'];
    }
}
