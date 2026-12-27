<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Adapters;

use App\Modules\Compute\Services\ComputeProvisioningAdapter;
use App\Modules\Domains\Services\DomainProvisioningAdapter;
use App\Modules\EmailServices\Services\EmailProvisioningAdapter;
use App\Modules\Hosting\Services\HostingProvisioningAdapter;
use App\Modules\Provisioning\Models\Service;
use Illuminate\Support\Facades\DB;

/** Picks the adapter for a service from its provider account. Unknown or manual providers → ManualAdapter. */
final class AdapterRegistry
{
    /** @return array<string, class-string<ProvisioningAdapter>> provider.adapter → class (none automated yet) */
    public static function adapters(): array
    {
        return [];
    }

    public function for(Service $service): ProvisioningAdapter
    {
        // Domain registrations and transfers are fulfilled through the TLD's registrar (Phase 11).
        if (DB::table('domains')->where('service_id', $service->id)->exists()) {
            return app(DomainProvisioningAdapter::class);
        }
        // Plans mapped to a control panel package are provisioned on a panel server (Phase 09).
        if ($service->plan_id && DB::table('hosting_packages')->where(['plan_id' => $service->plan_id, 'active' => true])->exists()) {
            return app(HostingProvisioningAdapter::class);
        }
        // Plans with a compute profile are provisioned on a hypervisor or cloud account (Phase 10).
        if ($service->plan_id && DB::table('compute_profiles')->where(['plan_id' => $service->plan_id, 'active' => true])->exists()) {
            return app(ComputeProvisioningAdapter::class);
        }
        // Plans mapped to an email package are provisioned on a mailbox platform (Phase 12).
        if ($service->plan_id && DB::table('email_packages')->where(['plan_id' => $service->plan_id, 'active' => true])->exists()) {
            return app(EmailProvisioningAdapter::class);
        }
        $adapter = $service->provider_account_id
            ? DB::table('provider_accounts as a')->join('providers as p', 'p.id', '=', 'a.provider_id')->where('a.id', $service->provider_account_id)->where('p.status', 'active')->value('p.adapter')
            : null;

        return app(self::adapters()[(string) $adapter] ?? ManualAdapter::class);
    }
}
