<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Companies\Services\OrganizationService;
use App\Modules\Identity\Models\User;
use Database\Seeders\Demo\DemoCustomerBuilder;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Local development only: creates (or reuses) a customer account and fills a new organisation with
 * labelled demo services, billing and support data so the customer portal can be explored.
 */
final class CreateDemoCustomer extends Command
{
    protected $signature = 'nelsis:demo-customer {email} {--name=Demo Customer} {--password= : Omit to be prompted} {--organization=Demo Organisation (demo data)}';

    protected $description = 'LOCAL ONLY — create a customer with demo services, invoices, domains and tickets for the portal';

    public function handle(OrganizationService $organizations): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('Demo customer data can only be created when APP_ENV is local or testing.');

            return self::FAILURE;
        }
        if (! DB::table('products')->where('slug', 'vps')->exists()) {
            $this->call('db:seed', ['--class' => DemoContentSeeder::class, '--force' => true]);
        }
        $email = strtolower((string) $this->argument('email'));
        $user = User::query()->where('email', $email)->first();
        if (! $user) {
            $password = (string) ($this->option('password') ?: $this->secret('Password for the demo customer (min 10 characters)'));
            if (strlen($password) < 10) {
                $this->error('The password must be at least 10 characters.');

                return self::FAILURE;
            }
            $user = User::query()->create(['name' => (string) $this->option('name'), 'email' => $email, 'password' => $password, 'status' => 'active', 'locale' => 'en']);
            $user->forceFill(['email_verified_at' => now()])->save();
        }
        $org = $organizations->create($user, ['name' => (string) $this->option('organization')]);
        $ids = (new DemoCustomerBuilder)->build($org, $user);

        $this->info("Demo data created for {$email} in organisation {$org->id}.");
        $this->line(sprintf('  %d services, %d domains, %d invoices, %d tickets', count(array_filter(array_keys($ids), fn ($k) => str_starts_with($k, 'service_'))),
            count(array_filter(array_keys($ids), fn ($k) => str_starts_with($k, 'domain_'))), count(array_filter(array_keys($ids), fn ($k) => str_starts_with($k, 'invoice_'))),
            count(array_filter(array_keys($ids), fn ($k) => str_starts_with($k, 'ticket_')))));

        return self::SUCCESS;
    }
}
