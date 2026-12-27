<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Seeder strategy
 *
 *  Reference seeders (every environment, idempotent — safe to re-run on deploy):
 *    ReferenceDataSeeder        ISO currencies and countries; enables currencies from ENABLED_CURRENCIES
 *    AccessControlSeeder        permissions, staff roles, customer organisation roles
 *    LedgerAccountsSeeder       system chart of accounts for the double-entry ledger
 *    SupportDepartmentsSeeder   ticket departments
 *    SupportReferenceSeeder     ticket categories and status page components (no SLA targets)
 *    ProvidersSeeder            the "manual" provider (staff-provisioned services)
 *    CatalogAttributesSeeder    package attribute definitions per product type (no values, prices or capacity)
 *    PaymentGatewaysSeeder      payment methods (account balance on; bank transfer and SSLCommerz off until configured)
 *
 *  Demo seeder (local/testing only, refuses to run elsewhere):
 *    DemoContentSeeder          the Phase 02 demo catalog, locations, TLD prices and starter content,
 *                               flagged so the API returns meta.demo = true while it is present
 *
 * Business data that only Nelsis Limited can supply (real prices, legal entity and tax details, SLA
 * targets, payment gateway credentials, staff accounts) is never seeded. Staff accounts are created
 * with `php artisan nelsis:staff:create`.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            ReferenceDataSeeder::class,
            AccessControlSeeder::class,
            ManagementReferenceSeeder::class,
            IntegrationCatalogSeeder::class,
            AiReferenceSeeder::class,
            LedgerAccountsSeeder::class,
            SupportDepartmentsSeeder::class,
            SupportReferenceSeeder::class,
            ProvidersSeeder::class,
            CatalogAttributesSeeder::class,
            PaymentGatewaysSeeder::class,
        ]);

        if (app()->environment('local')) {
            $this->call(DemoContentSeeder::class);
            $this->call(DemoSupportContentSeeder::class);
        }
    }
}
