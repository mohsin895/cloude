<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Services;

use App\Modules\EmailServices\Mailbox\MailboxFactory;
use App\Modules\EmailServices\Mailbox\MailException;
use App\Modules\Providers\Models\ProviderAccount;
use App\Modules\Provisioning\Adapters\ProvisioningAdapter;
use App\Modules\Provisioning\Models\ProvisioningJob;
use App\Modules\Provisioning\Models\Service;
use Illuminate\Support\Facades\DB;

/**
 * Fulfils a paid business email plan. The "service" is an entitlement (mailboxes, domains, storage pool) on a mailbox platform:
 * this adapter attaches the service to a platform account that answered a live check just now, and adds the domain from the order
 * when there is one. Mailboxes are created later by the customer, after the domain is verified. With no tested platform, or no
 * email package mapped to the plan, the job goes to staff instead.
 */
final class EmailProvisioningAdapter implements ProvisioningAdapter
{
    public function __construct(private readonly MailLifecycle $lifecycle) {}

    public function create(Service $service, ProvisioningJob $job): array
    {
        $package = MailEntitlements::package($service->id);
        if (! $package) {
            return ['status' => 'manual', 'message' => 'No active email package is mapped to this plan.'];
        }
        $account = $service->mail_account_id ? ProviderAccount::query()->with('provider')->find($service->mail_account_id) : MailLifecycle::defaultAccount();
        if (! $account || $account->status !== 'active' || ! MailboxFactory::supports((string) $account->provider?->adapter)) {
            return ['status' => 'manual', 'message' => 'No tested mail platform is available for automated business email.'];
        }
        try {
            $check = MailboxFactory::for($account)->verify();   // a live call: the platform must answer before we call the service active
        } catch (MailException $e) {
            return $e->kind === 'transient' || $e->kind === 'ambiguous'
                ? ['status' => 'failed', 'message' => 'The mail platform did not answer: '.$e->getMessage()]
                : ['status' => 'manual', 'message' => 'The mail platform could not be reached with its saved credentials: '.$e->getMessage()];
        }
        DB::table('services')->where('id', $service->id)->update(['mail_account_id' => $account->id, 'updated_at' => now()]);
        $service->mail_account_id = $account->id;
        $itemId = DB::table('order_item_services')->where('service_id', $service->id)->value('order_item_id');
        $domain = $itemId ? strtolower(trim((string) DB::table('order_items')->where('id', $itemId)->value('domain'))) : '';
        if ($domain !== '' && ! DB::table('mail_domains')->where('domain', $domain)->exists()) {
            try {
                $this->lifecycle->addDomain($service, $domain, null, true);
            } catch (\Throwable $e) {
                // the package is active either way; the customer can add the domain from the portal
            }
        }

        return ['status' => 'succeeded', 'provider_ref' => (string) $account->id, 'message' => 'Business email activated on a verified mail platform ('.$check['detail'].')'];
    }
}
