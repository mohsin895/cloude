<?php

declare(strict_types=1);

namespace App\Modules\Domains\Services;

use App\Modules\Domains\Registrar\RegistrarFactory;
use App\Modules\Providers\Models\ProviderAccount;
use Illuminate\Support\Facades\DB;
use Throwable;

/** What can be done to one domain online: the registrar adapter's verified capabilities, narrowed by the TLD's own rules. */
final class DomainCapabilities
{
    /** @return array<string, bool> */
    public static function for(object $d): array
    {
        $none = ['managed' => false, 'nameservers' => false, 'lock' => false, 'privacy' => false, 'dnssec' => false, 'transfer_out' => false, 'transfer_cancel' => false, 'dns' => false, 'renew' => false, 'contacts_update' => false, 'registrar_auto_renew' => false];
        if (! $d->registrar_account_id) {
            return $none;
        }
        $account = ProviderAccount::query()->with('provider')->find($d->registrar_account_id);
        if (! $account || $account->status !== 'active' || ! RegistrarFactory::supports((string) $account->provider?->adapter)) {
            return $none;
        }
        try {
            $c = RegistrarFactory::for($account)->capabilities();
        } catch (Throwable) {
            return $none;
        }
        $tld = DB::table('tlds')->where('id', $d->tld_id)->first();
        $active = in_array($d->status, ['active', 'expiring'], true);

        return [
            'managed' => true,
            'nameservers' => $active && ($c['nameservers'] ?? false),
            'lock' => $active && ($c['lock'] ?? false) && (bool) ($tld->lock_supported ?? true),
            'privacy' => $active && ($c['privacy'] ?? false) && (bool) ($tld->privacy_available ?? false),
            'dnssec' => $active && ($c['dnssec'] ?? false) && (bool) ($tld->dnssec_supported ?? false),
            'transfer_out' => $active && (($c['auth_code_email'] ?? false) || ($c['auth_code_returned'] ?? false)),
            'transfer_cancel' => $d->status === 'pending_transfer_in' && ($c['transfer_cancel'] ?? false),
            'dns' => ($c['dns'] ?? false),
            'renew' => in_array($d->status, ['active', 'expiring', 'expired'], true),
            'contacts_update' => (bool) ($c['contacts_update'] ?? false),
            'registrar_auto_renew' => (bool) config('nelsis.domains.registrar_auto_renew') && ($c['auto_renew'] ?? false),
        ];
    }
}
