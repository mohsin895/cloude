<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Providers\Models\Provider;
use App\Modules\Providers\Models\ProviderAccount;
use Illuminate\Database\Seeder;

/**
 * The "manual" provider represents services that staff provision by hand. It has no credentials and no
 * API: provisioning jobs for it become staff tasks. Real provider adapters are added per contract.
 */
class ProvidersSeeder extends Seeder
{
    public function run(): void
    {
        $provider = Provider::query()->updateOrCreate(['adapter' => 'manual'], ['name' => 'Manual provisioning', 'type' => 'manual', 'status' => 'active']);
        // Compute integrations (Phase 10). Accounts (endpoints, credentials) are added by staff; nothing is connected until then.
        foreach ([['proxmox', 'Proxmox VE', 'virtualization'], ['virtualizor', 'Virtualizor', 'virtualization'], ['solusvm', 'SolusVM', 'virtualization'],
            ['hetzner_cloud', 'Hetzner Cloud', 'cloud'], ['hetzner_robot', 'Hetzner Robot (dedicated)', 'dedicated']] as [$adapter, $name, $type]) {
            Provider::query()->updateOrCreate(['adapter' => $adapter], ['name' => $name, 'type' => $type, 'status' => 'active']);
        }
        // Registrar integrations (Phase 11). Staff add the account (token, account id) and assign it to TLDs.
        Provider::query()->updateOrCreate(['adapter' => 'dnsimple'], ['name' => 'DNSimple', 'type' => 'registrar', 'status' => 'active']);
        // Email (Phase 12): two separate families. Mailbox hosting stores customers' mail; transactional delivery sends platform mail.
        Provider::query()->updateOrCreate(['adapter' => 'mailcow'], ['name' => 'Mailcow', 'type' => 'mailbox_hosting', 'status' => 'active']);
        Provider::query()->updateOrCreate(['adapter' => 'postmark'], ['name' => 'Postmark', 'type' => 'transactional_email', 'status' => 'active']);
        Provider::query()->updateOrCreate(['adapter' => 'smtp'], ['name' => 'SMTP relay', 'type' => 'transactional_email', 'status' => 'active']);
        ProviderAccount::query()->firstOrCreate(
            ['provider_id' => $provider->id, 'label' => 'Manual (staff)'],
            ['status' => 'active', 'capabilities' => ['create' => 'manual', 'suspend' => 'manual', 'terminate' => 'manual']],
        );
    }
}
