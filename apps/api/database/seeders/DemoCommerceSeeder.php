<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Billing\Models\BillingEntity;
use App\Modules\Payments\Models\PaymentGateway;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Development-only commerce setup so checkout can be exercised end to end: a clearly labelled
 * development billing entity, the payment sandbox, and demo bank-transfer instructions that point to
 * no real account. Refuses to run outside local/testing.
 */
class DemoCommerceSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('DemoCommerceSeeder only runs in local or testing environments.');
        }
        $this->call(PaymentGatewaysSeeder::class);

        BillingEntity::query()->firstOrCreate(['invoice_prefix' => 'DEV'], [
            'name' => 'Nelsis Limited (development)', 'legal_name' => 'Nelsis Limited — development record, not for real invoices',
            'tax_number' => null, 'country_code' => 'BD', 'active' => true,
            'address' => ['line1' => 'Development record — replace before launch', 'city' => 'Dhaka', 'country' => 'BD'],
        ]);
        PaymentGateway::query()->updateOrCreate(['code' => 'sandbox'], [
            'name' => 'Test payment (sandbox)', 'driver' => 'sandbox', 'enabled' => true, 'test_mode' => true,
            'currencies' => (array) config('nelsis.money.enabled_currencies'), 'sort' => 5,
            'description' => 'Development only. Opens a test payment page where you approve or decline. No money moves.',
        ]);
        PaymentGateway::query()->where('code', 'bank-transfer')->update([
            'enabled' => true,
            'instructions' => "DEMO BANK DETAILS — not a real account.\nBank: Demo Bank Ltd\nAccount name: Nelsis Limited (demo)\nAccount number: 0000-0000-0000\nUse your payment reference as the transfer description.",
        ]);
    }
}
