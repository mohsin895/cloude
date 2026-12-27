<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Billing\Models\BillingEntity;
use Illuminate\Console\Command;

/** Records the legal entity that issues invoices. Checkout stays closed until one exists. */
final class CreateBillingEntity extends Command
{
    protected $signature = 'nelsis:billing-entity {prefix : Invoice number prefix, e.g. NCL} {--name=} {--legal-name=} {--tax-number=} {--country=BD}
        {--line1=} {--line2=} {--city=} {--postal-code=}';

    protected $description = 'Create or update the billing entity that issues order invoices';

    public function handle(): int
    {
        $prefix = strtoupper((string) $this->argument('prefix'));
        if (! preg_match('/^[A-Z0-9]{2,12}$/', $prefix) || $prefix === 'DEMO') {
            $this->error('Use 2–12 letters or digits for the prefix (DEMO is reserved).');

            return self::FAILURE;
        }
        foreach (['name', 'legal-name', 'line1', 'city'] as $required) {
            if (! $this->option($required)) {
                $this->error("--{$required} is required: invoices must show the company's real legal details.");

                return self::FAILURE;
            }
        }
        $entity = BillingEntity::query()->updateOrCreate(['invoice_prefix' => $prefix], [
            'name' => $this->option('name'), 'legal_name' => $this->option('legal-name'), 'tax_number' => $this->option('tax-number') ?: null,
            'country_code' => strtoupper((string) $this->option('country')), 'active' => true,
            'address' => array_filter(['line1' => $this->option('line1'), 'line2' => $this->option('line2'), 'city' => $this->option('city'),
                'postal_code' => $this->option('postal-code'), 'country' => strtoupper((string) $this->option('country'))]),
        ]);
        $this->info("Billing entity {$entity->invoice_prefix} ({$entity->legal_name}) is active. Set ORDER_BILLING_ENTITY={$prefix} if more than one entity is active.");

        return self::SUCCESS;
    }
}
