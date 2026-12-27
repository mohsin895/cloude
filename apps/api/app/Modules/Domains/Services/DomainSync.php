<?php

declare(strict_types=1);

namespace App\Modules\Domains\Services;

use App\Modules\Domains\Registrar\RegistrarAdapter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Brings one domain in line with what its registrar says. The registrar is the source of truth for expiry, state,
 * privacy, name servers and DNSSEC. A domain the registrar does not know, or shows as not registered, is flagged for staff:
 * NELSIS never marks one transferred out or deleted on its own.
 */
final class DomainSync
{
    /** @return array<string, mixed> */
    public function pull(object $d, RegistrarAdapter $a): array
    {
        $caps = $a->capabilities();
        $snap = $a->read($d->fqdn);
        if (! $snap) {
            DB::table('domains')->where('id', $d->id)->update(['sync_error' => 'The registrar has no record of this domain.', 'registrar_synced_at' => now(), 'updated_at' => now()]);

            return ['found' => false];
        }
        $upd = ['registrar_state' => $snap['raw_state'], 'registrar_synced_at' => now(), 'sync_error' => null, 'updated_at' => now()];
        if ($snap['state'] !== 'registered') {
            $upd['sync_error'] = "The registrar shows this domain as “{$snap['raw_state']}”, not registered with them. Check it with the registrar.";
        }
        if ($snap['expires_at']) {
            $upd['expires_at'] = CarbonImmutable::parse($snap['expires_at']);
        }
        if ($snap['privacy'] !== null && ($caps['privacy'] ?? false)) {
            $upd['privacy'] = $snap['privacy'];
        }
        if (config('nelsis.domains.registrar_auto_renew') && $snap['auto_renew'] !== null) {
            $upd['auto_renew'] = $snap['auto_renew'];
        }
        if (($caps['nameservers'] ?? false)) {
            $upd['nameservers'] = json_encode($a->nameservers($d->fqdn));
        }
        if (($caps['dnssec'] ?? false) && DB::table('tlds')->where('id', $d->tld_id)->value('dnssec_supported')) {
            $upd['dnssec'] = $a->dnssec($d->fqdn);
        }
        DB::table('domains')->where('id', $d->id)->update($upd);

        $status = $this->derivedStatus($d, $snap);
        if ($status && $status !== $d->status && DomainStateMachine::can($d->status, $status)) {
            DomainStateMachine::move($d->id, $status, 'registrar sync');
        }
        if ($d->transfer_ref && ! in_array((string) $d->transfer_state, ['completed', 'cancelled', 'failed'], true) && $snap['state'] !== 'registered') {
            if ($t = $a->transferStatus($d->fqdn, (string) $d->transfer_ref)) {
                DB::table('domains')->where('id', $d->id)->update(['transfer_state' => $t['state'], 'transfer_message' => $t['description'], 'updated_at' => now()]);
            }
        }
        if (($caps['dns'] ?? false) && in_array($status ?? $d->status, ['active', 'expiring'], true)) {
            $this->ensureZone($d, $a);
        }

        return ['found' => true, 'state' => $snap['raw_state'], 'expires_at' => $snap['expires_at'], 'status' => $status ?? $d->status];
    }

    /** @param array<string, mixed> $snap */
    private function derivedStatus(object $d, array $snap): ?string
    {
        if (in_array($d->status, ['pending_registration', 'pending_transfer_in', 'transferred_out', 'pending_delete', 'redemption'], true) || $snap['state'] === 'other' && $snap['raw_state'] === '') {
            return null;
        }
        $exp = $snap['expires_at'] ? CarbonImmutable::parse($snap['expires_at']) : null;
        if ($snap['state'] === 'expired' || ($exp && $exp->isPast())) {
            return 'expired';
        }
        if ($exp && $exp->lt(now()->addDays(30))) {
            return 'expiring';
        }

        return 'active';
    }

    private function ensureZone(object $d, RegistrarAdapter $a): void
    {
        $zone = DB::table('dns_zones')->where('domain_id', $d->id)->first();
        if (! $zone) {
            $id = strtolower((string) Str::ulid());
            DB::table('dns_zones')->insert(['id' => $id, 'organization_id' => $d->organization_id, 'domain_id' => $d->id, 'name' => $d->fqdn, 'provider_account_id' => $d->registrar_account_id,
                'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
            $zone = DB::table('dns_zones')->where('id', $id)->first();
        } elseif (! $zone->provider_account_id) {
            DB::table('dns_zones')->where('id', $zone->id)->update(['provider_account_id' => $d->registrar_account_id, 'updated_at' => now()]);
        }
        app(DomainOperations::class)->queuePublish($zone->id);
    }
}
