<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Catalog\Models\CatalogAttribute;
use Illuminate\Database\Seeder;

/**
 * The package attribute definitions for each attribute set (what a hosting, server, GPU or email
 * package can describe). These are definitions only: they carry no values, prices or capacity.
 * Existing definitions are left as staff edited them; only missing ones are added.
 */
class CatalogAttributesSeeder extends Seeder
{
    /** set → list of [key, label, data_type, unit, filterable, highlight, options] */
    public const DEFINITIONS = [
        'hosting' => [
            ['storage', 'NVMe storage', 'integer', 'GB', true, true, null],
            ['bandwidth', 'Bandwidth', 'decimal', 'TB', true, false, null],
            ['websites', 'Websites', 'integer', null, true, true, null],
            ['databases', 'Databases', 'integer', null, true, false, null],
            ['email_accounts', 'Email accounts', 'integer', null, true, true, null],
            ['cpu', 'CPU cores', 'integer', null, true, false, null],
            ['ram', 'RAM', 'integer', 'GB', true, false, null],
            ['ssl', 'SSL certificates', 'text', null, false, false, null],
            ['backup', 'Backups', 'text', null, false, false, null],
        ],
        'server' => [
            ['vcpu', 'vCPU', 'integer', null, true, true, null],
            ['ram', 'RAM', 'integer', 'GB', true, true, null],
            ['storage', 'NVMe storage', 'integer', 'GB', true, true, null],
            ['bandwidth', 'Bandwidth', 'decimal', 'TB', true, true, null],
            ['ipv4', 'IPv4 addresses', 'integer', null, true, false, null],
            ['port_speed', 'Network port', 'decimal', 'Gbps', false, false, null],
            ['os', 'Operating systems', 'list', null, false, false, null],
            ['virtualization', 'Virtualisation', 'enum', null, false, false, ['KVM', 'KVM with dedicated cores', 'Bare metal']],
            ['management', 'Management level', 'enum', null, false, false, ['Unmanaged', 'Managed', 'Fully managed']],
        ],
        'gpu' => [
            ['gpu_model', 'GPU model', 'text', null, false, true, null],
            ['gpu_count', 'GPUs', 'integer', null, true, true, null],
            ['vram', 'VRAM per GPU', 'integer', 'GB', true, true, null],
            ['vcpu', 'vCPU', 'integer', null, true, false, null],
            ['ram', 'RAM', 'integer', 'GB', true, false, null],
            ['storage', 'NVMe storage', 'integer', 'GB', true, false, null],
            ['network', 'Network capacity', 'decimal', 'Gbps', false, false, null],
            ['billing_unit', 'Billing unit', 'enum', null, false, false, ['Hourly', 'Monthly']],
        ],
        'email' => [
            ['mailboxes', 'Mailboxes', 'integer', null, true, true, null],
            ['storage_per_mailbox', 'Storage per mailbox', 'integer', 'GB', true, true, null],
            ['domains', 'Domains', 'integer', null, true, false, null],
            ['security', 'Security features', 'list', null, false, false, null],
        ],
        'ssl' => [
            ['validation', 'Validation', 'enum', null, true, true, ['Domain (DV)', 'Organisation (OV)', 'Extended (EV)']],
            ['domains_covered', 'Domains covered', 'integer', null, false, true, null],
            ['wildcard', 'Wildcard', 'boolean', null, false, false, null],
            ['issuance', 'Typical issuance', 'text', null, false, false, null],
        ],
        'backup' => [
            ['storage', 'Backup storage', 'integer', 'GB', true, true, null],
            ['retention', 'Retention', 'integer', 'days', true, true, null],
            ['frequency', 'Frequency', 'text', null, false, false, null],
        ],
        'cdn' => [
            ['bandwidth', 'Included transfer', 'decimal', 'TB', true, true, null],
            ['zones', 'Zones', 'integer', null, false, true, null],
        ],
    ];

    public function run(): void
    {
        foreach (self::DEFINITIONS as $set => $defs) {
            foreach ($defs as $i => [$key, $label, $type, $unit, $filterable, $highlight, $options]) {
                CatalogAttribute::query()->firstOrCreate(['attribute_set' => $set, 'key' => $key], [
                    'label' => $label, 'data_type' => $type, 'unit' => $unit, 'options' => $options,
                    'filterable' => $filterable, 'comparable' => true, 'highlight' => $highlight, 'sort' => $i * 10,
                ]);
            }
        }
    }
}
