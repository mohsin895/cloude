<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Billing\Models\LedgerAccount;
use Illuminate\Database\Seeder;

/** System chart of accounts. Codes are stable identifiers referenced by posting rules. */
class LedgerAccountsSeeder extends Seeder
{
    private const ACCOUNTS = [
        ['1000', 'Cash held at payment gateways', 'asset'],
        ['1010', 'Bank accounts', 'asset'],
        ['1100', 'Accounts receivable', 'asset'],
        ['2000', 'Customer wallet balances', 'liability'],
        ['2100', 'Deferred revenue', 'liability'],
        ['2200', 'Tax payable', 'liability'],
        ['2300', 'Affiliate commissions payable', 'liability'],
        ['2400', 'Refunds payable', 'liability'],
        ['3000', 'Retained earnings', 'equity'],
        ['4000', 'Revenue — hosting and servers', 'revenue'],
        ['4100', 'Revenue — domains', 'revenue'],
        ['4200', 'Revenue — email and add-ons', 'revenue'],
        ['4300', 'Revenue — managed services', 'revenue'],
        ['4900', 'Discounts and credits', 'revenue'],
        ['5000', 'Payment gateway fees', 'expense'],
        ['5100', 'Provider costs', 'expense'],
        ['5200', 'Affiliate commissions', 'expense'],
        ['5900', 'FX gains and losses', 'expense'],
    ];

    public function run(): void
    {
        foreach (self::ACCOUNTS as [$code, $name, $type]) {
            LedgerAccount::query()->updateOrCreate(['code' => $code], ['name' => $name, 'type' => $type, 'is_system' => true]);
        }
    }
}
