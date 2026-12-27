<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * DEVELOPMENT AND TESTS ONLY. Maps the demo "business-email" plans to email package limits so the email engine can be exercised.
 * The figures are invented for development and are not real offers; in production staff create packages in the email console.
 */
class DemoEmailPackagesSeeder extends Seeder
{
    public function run(): void
    {
        $rows = ['mail-basic' => ['Mail Basic (demo)', 5, 1, 5120, 10240, 25600, 100], 'mail-pro' => ['Mail Pro (demo)', 25, 5, 10240, 51200, 256000, 300]];
        foreach ($rows as $slug => [$name, $boxes, $domains, $per, $max, $pool, $send]) {
            $plan = DB::table('plans as pl')->join('products as p', 'p.id', '=', 'pl.product_id')->where(['p.slug' => 'business-email', 'pl.slug' => $slug])->value('pl.id');
            if (! $plan) {
                continue;
            }
            DB::table('email_packages')->updateOrInsert(['plan_id' => $plan], ['id' => DB::table('email_packages')->where('plan_id', $plan)->value('id') ?? strtolower((string) Str::ulid()), 'name' => $name,
                'mailboxes_included' => $boxes, 'domains_included' => $domains, 'storage_per_mailbox_mb' => $per, 'max_mailbox_quota_mb' => $max, 'storage_pool_mb' => $pool, 'send_limit_per_hour' => $send,
                'features' => json_encode(['spam_filtering' => true, 'anti_phishing' => true, 'imap' => true, 'smtp' => true, 'webmail' => true, 'migration' => true]), 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }
}
