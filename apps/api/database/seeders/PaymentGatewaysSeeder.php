<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Payments\Models\PaymentGateway;
use Illuminate\Database\Seeder;

/**
 * Payment methods the platform knows how to run. Created once and never overwritten, so settings staff
 * change in the admin console survive re-seeding. Nothing is enabled that needs business details:
 * bank transfer needs the company's bank instructions and every online provider needs its own merchant credentials
 * (and starts in sandbox mode).
 */
class PaymentGatewaysSeeder extends Seeder
{
    public function run(): void
    {
        $currencies = (array) config('nelsis.money.enabled_currencies');
        $rows = [
            ['code' => 'wallet', 'name' => 'Account balance', 'driver' => 'wallet', 'enabled' => true, 'currencies' => $currencies, 'sort' => 10,
                'description' => 'Pay with credit already on your account.'],
            ['code' => 'bank-transfer', 'name' => 'Bank transfer', 'driver' => 'bank_transfer', 'enabled' => false, 'currencies' => ['BDT'], 'sort' => 30,
                'description' => 'Transfer to our bank account. Services start once our team confirms the money has arrived.', 'payment_window_hours' => 120],
            ['code' => 'sslcommerz', 'name' => 'Card, mobile banking or internet banking', 'driver' => 'sslcommerz', 'enabled' => false, 'test_mode' => true, 'currencies' => ['BDT'], 'sort' => 20,
                'supports_refunds' => true, 'description' => 'Pay securely on SSLCommerz with Visa, Mastercard, bKash, Nagad and more.'],
            ['code' => 'aamarpay', 'name' => 'aamarPay', 'driver' => 'aamarpay', 'enabled' => false, 'test_mode' => true, 'currencies' => ['BDT'], 'sort' => 22,
                'supports_refunds' => false, 'description' => 'Pay with cards, bKash, Nagad and internet banking through aamarPay.'],
            ['code' => 'shurjopay', 'name' => 'shurjoPay', 'driver' => 'shurjopay', 'enabled' => false, 'test_mode' => true, 'currencies' => ['BDT'], 'sort' => 24,
                'supports_refunds' => false, 'description' => 'Pay with cards and mobile banking through shurjoPay.'],
            ['code' => 'stripe', 'name' => 'Card payment (Stripe)', 'driver' => 'stripe', 'enabled' => false, 'test_mode' => true, 'currencies' => ['USD'], 'sort' => 26,
                'supports_refunds' => true, 'description' => 'Pay by international credit or debit card.'],
            ['code' => 'paypal', 'name' => 'PayPal', 'driver' => 'paypal', 'enabled' => false, 'test_mode' => true, 'currencies' => ['USD'], 'sort' => 28,
                'supports_refunds' => true, 'description' => 'Pay with your PayPal account or a card through PayPal.'],
        ];
        foreach ($rows as $row) {
            PaymentGateway::query()->firstOrCreate(['code' => $row['code']], $row);
        }
    }
}
