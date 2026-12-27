<?php

declare(strict_types=1);

namespace App\Modules\Domains\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Domains\Registrar\RegistrarException;
use App\Modules\Domains\Registrar\RegistrarFactory;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Providers\Models\ProviderAccount;
use App\Modules\Provisioning\Adapters\ProvisioningAdapter;
use App\Modules\Provisioning\Models\ProvisioningJob;
use App\Modules\Provisioning\Models\Service;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Fulfils a paid domain order item (register, transfer in, renew) through the registrar assigned to the TLD.
 *
 * Nothing here reports a result. It only queues the operation; the service turns active when DomainOperations has read the
 * domain back from the registrar. Anything we cannot do safely goes to staff as a manual job: manual TLDs, TLDs that need
 * registry-specific extra data, premium names, a TLD with no registrar account, incomplete registrant details.
 */
final class DomainProvisioningAdapter implements ProvisioningAdapter
{
    public function __construct(private readonly DomainOperations $operations) {}

    public function create(Service $service, ProvisioningJob $job): array
    {
        $d = DB::table('domains')->where('service_id', $service->id)->first();
        if (! $d) {
            return ['status' => 'manual', 'message' => 'No domain record exists for this service.'];
        }
        if (in_array($d->status, ['active', 'expiring'], true)) {
            return ['status' => 'succeeded', 'provider_ref' => $d->registrar_ref];
        }
        $request = (array) $job->request;
        $kind = (string) ($request['kind'] ?? 'domain_register');
        $item = ! empty($request['item_id']) ? OrderItem::query()->with('order')->whereKey($request['item_id'])->first() : null;
        [$adapter, $why] = $this->route($d, $kind === 'domain_transfer' ? 'transfer_in' : 'register');
        if (! $adapter) {
            return ['status' => 'manual', 'message' => $why];
        }
        $account = $adapter; // route() returns the registrar's provider account

        try {
            $this->registrant($d, $item);
        } catch (ApiException $e) {
            return ['status' => 'manual', 'message' => 'The registrant details are incomplete: '.collect((array) ($e->extra['errors'] ?? []))->flatten()->implode(' ')];
        }

        $years = max(1, (int) ($item->years ?? $request['years'] ?? 1));
        $domain = DB::table('domains')->where('id', $d->id)->first();
        if ($kind === 'domain_register') {
            // Ask the registrar once more before any money is spent: taken or premium never reaches the register call.
            try {
                $c = RegistrarFactory::for($account)->check($d->fqdn);
                if ($c['status'] === 'taken') {
                    return ['status' => 'failed', 'message' => "{$d->fqdn} is no longer available. Our team will refund the domain."];
                }
                if ($c['premium']) {
                    return ['status' => 'manual', 'message' => "{$d->fqdn} is a premium name with its own price. Staff must confirm the price with the customer before it is registered."];
                }
            } catch (RegistrarException) {
                // the register call itself is refused for a taken name; an outage is handled by the retry runner
            }
            $op = $this->operations->enqueue($domain, 'register', ['years' => $years, 'privacy' => false, 'order_item_id' => $item?->id], 'order_item:'.($item->id ?? $service->id).':register');
        } else {
            $enc = $item ? (string) (((array) $item->config)['auth_code_enc'] ?? '') : '';
            if ($enc === '') {
                return ['status' => 'manual', 'message' => 'No authorization (EPP) code is on this order. Ask the customer for it.'];
            }
            $op = $this->operations->enqueue($domain, 'transfer_in', ['years' => $years, 'privacy' => false, 'auth_code_enc' => $enc, 'order_item_id' => $item->id], 'order_item:'.$item->id.':transfer');
        }

        return ['status' => 'pending', 'operation_id' => $op->id, 'message' => $kind === 'domain_transfer' ? "Transfer of {$d->fqdn} submitted to the registrar." : "Registering {$d->fqdn} with the registrar."];
    }

    /** Queue the renewal for a paid renewal order item. @return array{status:string, message?:?string, operation_id?:?string} */
    public function renew(Service $service, ProvisioningJob $job, OrderItem $item): array
    {
        $d = DB::table('domains')->where('service_id', $service->id)->first();
        if (! $d) {
            return ['status' => 'manual', 'message' => 'No domain record exists for this service.'];
        }
        [$adapter, $why] = $this->route($d, 'renew');
        if (! $adapter) {
            return ['status' => 'manual', 'message' => $why];
        }
        try {
            $op = $this->operations->enqueue($d, 'renew', ['years' => (int) $item->years, 'prev_expires_at' => $d->expires_at ? CarbonImmutable::parse($d->expires_at)->toIso8601String() : null, 'order_item_id' => $item->id], 'order_item:'.$item->id.':renew:'.substr(md5((string) $job->id), 0, 8));
        } catch (ApiException $e) {
            return ['status' => 'manual', 'message' => $e->getMessage()];
        }

        return ['status' => 'pending', 'operation_id' => $op->id, 'message' => "Renewing {$d->fqdn} with the registrar."];
    }

    /** @return array{0: ?object, 1: string} the TLD row (or null) and why it is manual */
    private function route(object $d, string $feature): array
    {
        $tld = DB::table('tlds')->where('id', $d->tld_id)->first();
        if (! $tld || $tld->manual) {
            return [null, ($tld->tld ?? 'This extension').' domains are handled by our domains team with the registry.'];
        }
        if ($tld->requires_extended_attributes) {
            return [null, "{$tld->tld} needs registry-specific details that the automated registrar flow does not collect; our team completes it."];
        }
        if (! $tld->registrar_account_id) {
            return [null, "No registrar is assigned to {$tld->tld} yet."];
        }
        $account = ProviderAccount::query()->with('provider')->find($tld->registrar_account_id);
        if (! $account || $account->status !== 'active' || $account->provider?->type !== 'registrar' || ! RegistrarFactory::supports((string) $account->provider->adapter)) {
            return [null, 'The registrar account for '.$tld->tld.' is not available for automated orders.'];
        }
        try {
            $ok = RegistrarFactory::for($account)->capabilities()[$feature] ?? false;
        } catch (Throwable) {
            $ok = false;
        }
        if (! $ok) {
            return [null, 'The registrar integration cannot '.str_replace('_', ' ', $feature).' automatically.'];
        }
        if (! $d->registrar_account_id) {
            DB::table('domains')->where('id', $d->id)->update(['registrar_account_id' => $account->id, 'updated_at' => now()]);
        }

        return [$account, ''];
    }

    /** Creates the registrant contact from the order the first time (billing contact and address), validated. */
    private function registrant(object $d, ?OrderItem $item): void
    {
        if (DB::table('domain_contacts')->where(['domain_id' => $d->id, 'role' => 'registrant'])->exists()) {
            return;
        }
        $o = $item?->order;
        $contact = (array) ($o->contact ?? []);
        $address = (array) ($o->billing_address ?? []);
        $company = (array) ($o->company ?? []);
        $c = DomainRules::contact([
            'first_name' => DomainRules::splitName((string) ($contact['name'] ?? ''))[0], 'last_name' => DomainRules::splitName((string) ($contact['name'] ?? ''))[1],
            'email' => $contact['email'] ?? '', 'phone' => $contact['phone'] ?? '', 'line1' => $address['line1'] ?? '', 'city' => $address['city'] ?? '',
            'postal_code' => $address['postal_code'] ?? '', 'country_code' => $address['country'] ?? '',
        ]);
        DB::table('domain_contacts')->insert([
            'id' => strtolower((string) Str::ulid()), 'domain_id' => $d->id, 'role' => 'registrant', 'name' => trim($c['first_name'].' '.$c['last_name']),
            'organization' => $company['name'] ?? null, 'email' => $c['email'], 'phone' => $c['phone'], 'line1' => $c['line1'], 'city' => $c['city'],
            'region' => $address['region'] ?? null, 'postal_code' => $c['postal_code'], 'country_code' => $c['country_code'], 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
