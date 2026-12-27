<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Reference data for the management platform: the default approval policies. Safe to repeat; it never overwrites a policy an
 * administrator has already edited. Thresholds are in the reporting currency and can be changed (or the policy turned off) in
 * the admin screen.
 */
class ManagementReferenceSeeder extends Seeder
{
    public function run(): void
    {
        $currency = (string) config('nelsis.billing.reporting_currency', 'BDT');
        // Starting thresholds, scaled to the reporting currency's magnitude; administrators set their own.
        $scale = $currency === 'BDT' ? 100 : 1;
        $rows = [
            ['action' => 'wallet.credit', 'label' => 'Manual wallet credit', 'enabled' => true, 'approver_permission' => 'wallets.adjust', 'threshold_amount' => number_format(500 * $scale, 2, '.', ''), 'threshold_currency' => $currency, 'expires_hours' => 72],
            ['action' => 'quotation.send', 'label' => 'Send a custom quotation', 'enabled' => true, 'approver_permission' => 'quotes.manage', 'threshold_amount' => number_format(5000 * $scale, 2, '.', ''), 'threshold_currency' => $currency, 'expires_hours' => 72],
            ['action' => 'reseller.apply_discount', 'label' => 'Apply a reseller tier discount', 'enabled' => true, 'approver_permission' => 'resellers.manage', 'threshold_amount' => null, 'threshold_currency' => null, 'expires_hours' => 72],
        ];
        foreach ($rows as $r) {
            DB::table('approval_policies')->insertOrIgnore($r + ['created_at' => now(), 'updated_at' => now()]);
        }
    }
}
