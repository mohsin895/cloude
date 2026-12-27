<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Core\Support\Money\MoneyMath;
use App\Modules\Billing\Models\BillingEntity;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Services\InvoiceNumberAllocator;
use App\Modules\Billing\Services\LedgerPoster;
use App\Modules\Companies\Models\Organization;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * DEVELOPMENT AND TESTS ONLY. Fills one organisation with a realistic, clearly labelled set of demo
 * records — services of every type with servers, IPs and GPUs, usage samples, domains, DNS, email,
 * subscriptions, 12 months of invoices and payments, a wallet, and support tickets — so the customer
 * portal can be developed and tested against real database rows. Requires DemoContentSeeder's catalog.
 * Production data comes from orders, provisioning and billing (later phases), never from here.
 */
final class DemoCustomerBuilder
{
    private CarbonImmutable $now;

    private string $orgId;

    private string $currency = 'BDT';

    /** Domain names are globally unique, so a second demo organisation gets suffixed names. */
    private string $sfx = '';

    /** @var array<string, string> */
    private array $ids = [];

    public function __construct(private readonly bool $withUsage = true) {}

    /** @return array<string, string> created ids by key (services, domains, zone, invoices…) */
    public function build(Organization $org, User $owner): array
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Demo customer data cannot be created in production.');
        }
        $this->now = CarbonImmutable::now();
        $this->orgId = $org->id;
        $this->sfx = DB::table('domains')->where('fqdn', 'nelsis-demo.com')->exists() ? '-'.substr($org->id, -5) : '';

        DB::transaction(function () use ($org, $owner) {
            $this->reference();
            $this->services();
            $this->domains();
            $this->email();
            $this->billing($org);
            $this->wallet();
            $this->tickets($owner);
        });
        if ($this->withUsage) {
            $this->usage();
        }

        return $this->ids;
    }

    private function reference(): void
    {
        $this->ids['entity'] = BillingEntity::query()->firstOrCreate(['invoice_prefix' => 'DEMO'], [
            'name' => 'Nelsis Limited (demo)', 'legal_name' => 'Nelsis Limited (demo data)', 'country_code' => 'BD',
            'address' => ['line1' => 'Demo address — not a real billing entity', 'city' => 'Dhaka', 'country_code' => 'BD'], 'tax_number' => 'DEMO-BIN',
        ])->id;
        $this->ids['gateway'] = DB::table('payment_gateways')->where('code', 'demo-recorded')->value('id') ?? tap(strtolower((string) Str::ulid()), fn ($id) => DB::table('payment_gateways')->insert([
            'id' => $id, 'code' => 'demo-recorded', 'name' => 'Recorded by staff (demo)', 'driver' => 'manual', 'enabled' => false,
            'currencies' => json_encode(['BDT', 'USD']), 'sort' => 99, 'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->ids['os'] = DB::table('os_templates')->where('slug', 'ubuntu-24-04')->whereNull('provider_account_id')->value('id') ?? tap(strtolower((string) Str::ulid()), fn ($id) => DB::table('os_templates')->insert([
            'id' => $id, 'slug' => 'ubuntu-24-04', 'name' => 'Ubuntu 24.04 LTS', 'family' => 'linux', 'version' => '24.04', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->ids['gpu_model'] = DB::table('gpu_models')->where('slug', 'demo-l40s')->value('id') ?? tap(strtolower((string) Str::ulid()), fn ($id) => DB::table('gpu_models')->insert([
            'id' => $id, 'slug' => 'demo-l40s', 'vendor' => 'NVIDIA', 'name' => 'L40S', 'memory_gb' => 48, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->ids['account'] = DB::table('provider_accounts as a')->join('providers as p', 'p.id', '=', 'a.provider_id')->where('p.adapter', 'manual')->value('a.id')
            ?? throw new RuntimeException('Run the reference seeders first (manual provider missing).');
        // Products for domain registrations (not a website category).
        $productId = DB::table('products')->where('slug', 'domain-registration')->value('id') ?? tap(strtolower((string) Str::ulid()), fn ($id) => DB::table('products')->insert([
            'id' => $id, 'slug' => 'domain-registration', 'name' => 'Domain registration', 'kind' => 'domain', 'summary' => 'Domain names', 'status' => 'active',
            'requires_domain' => false, 'sort' => 99, 'created_at' => now(), 'updated_at' => now(),
        ]));
        if (! DB::table('plans')->where(['product_id' => $productId, 'slug' => 'registration'])->exists()) {
            DB::table('plans')->insert(['id' => strtolower((string) Str::ulid()), 'product_id' => $productId, 'slug' => 'registration', 'name' => 'Domain registration',
                'specs' => '[]', 'features' => '[]', 'status' => 'active', 'availability' => 'available', 'featured' => false, 'sort' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function services(): void
    {
        $defs = [
            ['hosting', 'business-hosting', 'business', 'active', 'nelsis-demo'.$this->sfx.'.com', null],
            ['vps1', 'vps', 'vps-2', 'active', 'web-01', ['vcpu' => 2, 'ram' => 4096, 'disk' => 80, 'power' => 'running']],
            ['vps2', 'vps', 'vps-4', 'active', 'staging-01', ['vcpu' => 4, 'ram' => 8192, 'disk' => 160, 'power' => 'stopped']],
            ['vds', 'vds', 'vds-8', 'active', 'db-01', ['vcpu' => 8, 'ram' => 32768, 'disk' => 400, 'power' => 'running']],
            ['gpu', 'gpu', 'gpu-1x', 'active', 'ml-train-01', ['vcpu' => 16, 'ram' => 131072, 'disk' => 1000, 'power' => 'running', 'gpus' => 1]],
            ['dedicated', 'dedicated', 'ds-e16', 'suspended', 'bare-01', ['vcpu' => 16, 'ram' => 65536, 'disk' => 2000, 'power' => 'unknown']],
            ['email', 'business-email', 'mail-pro', 'active', 'Mail for nelsis-demo.com', null],
            ['ssl', 'ssl', 'ov', 'active', 'OV certificate — nelsis-demo.com', null],
            ['backup', 'backup', 'backup-100', 'active', 'Off-site backup 100 GB', null],
        ];
        $locations = DB::table('locations')->orderBy('sort')->pluck('id')->all();
        foreach ($defs as $i => [$key, $productSlug, $planSlug, $status, $label, $server]) {
            $plan = DB::table('plans as pl')->join('products as p', 'p.id', '=', 'pl.product_id')->where(['p.slug' => $productSlug, 'pl.slug' => $planSlug])->first(['pl.id', 'pl.product_id'])
                ?? throw new RuntimeException("Demo catalog missing {$productSlug}/{$planSlug}: run DemoContentSeeder.");
            $created = $this->now->subMonths(12 - $i % 3)->subDays($i * 3);
            $id = $this->service($plan->product_id, $plan->id, $status, $server ? $label : $label, $created, $locations[$i % max(1, count($locations))] ?? null, $status === 'suspended' ? 'overdue' : null);
            $this->ids['service_'.$key] = $id;
            if ($server) {
                $serverId = strtolower((string) Str::ulid());
                DB::table('servers')->insert([
                    'id' => $serverId, 'service_id' => $id, 'hostname' => $label.'.demo.nelsis.cloud', 'os_template_id' => $this->ids['os'],
                    'virtualization' => in_array($productSlug, ['dedicated', 'gpu'], true) ? 'dedicated' : ($productSlug === 'vds' ? 'vds' : 'kvm'),
                    'vcpu' => $server['vcpu'], 'ram_mb' => $server['ram'], 'disk_gb' => $server['disk'], 'power_state' => $server['power'],
                    'console_available' => false, 'created_at' => $created, 'updated_at' => $created,
                ]);
                DB::table('server_ip_addresses')->insert([
                    ['id' => strtolower((string) Str::ulid()), 'server_id' => $serverId, 'address' => $this->ip4(), 'version' => 4, 'is_primary' => true, 'rdns' => $label.'.demo.nelsis.cloud', 'created_at' => $created, 'updated_at' => $created],
                    ['id' => strtolower((string) Str::ulid()), 'server_id' => $serverId, 'address' => sprintf('2001:db8::%x', 0x1000 + DB::table('server_ip_addresses')->count()), 'version' => 6, 'is_primary' => false, 'rdns' => null, 'created_at' => $created, 'updated_at' => $created],
                ]);
                if (! empty($server['gpus'])) {
                    DB::table('gpu_allocations')->insert(['id' => strtolower((string) Str::ulid()), 'server_id' => $serverId, 'gpu_model_id' => $this->ids['gpu_model'], 'count' => $server['gpus'], 'created_at' => $created, 'updated_at' => $created]);
                }
            }
            if ($key === 'hosting') {
                DB::table('hosting_accounts')->insert(['id' => strtolower((string) Str::ulid()), 'service_id' => $id, 'panel_username' => 'nelsisdemo', 'primary_domain' => 'nelsis-demo'.$this->sfx.'.com',
                    'disk_limit_mb' => 51200, 'bandwidth_limit_mb' => 1048576, 'usage' => json_encode(['disk_mb' => 18342, 'bandwidth_mb' => 233472, 'databases' => 4, 'email_accounts' => 0]),
                    'usage_synced_at' => $this->now->subHours(2), 'created_at' => $created, 'updated_at' => $created]);
            }
        }
    }

    /** The next free address in the documentation ranges (RFC 5737); addresses are globally unique. */
    private function ip4(): string
    {
        $base = DB::table('server_ip_addresses')->where('version', 4)->count();

        return sprintf('%s.%d', ['192.0.2', '198.51.100', '203.0.113'][intdiv($base, 250) % 3], ($base % 250) + 1);
    }

    private function service(string $productId, string $planId, string $status, string $label, CarbonImmutable $created, ?string $locationId, ?string $suspension = null): string
    {
        $id = strtolower((string) Str::ulid());
        DB::table('services')->insert([
            'id' => $id, 'organization_id' => $this->orgId, 'product_id' => $productId, 'plan_id' => $planId, 'provider_account_id' => $this->ids['account'],
            'location_id' => $locationId, 'status' => $status, 'suspension_reason' => $suspension, 'provider_ref' => 'demo-'.substr($id, -8), 'label' => $label,
            'activated_at' => $created, 'suspended_at' => $status === 'suspended' ? $this->now->subDays(3) : null, 'created_at' => $created, 'updated_at' => $created,
        ]);
        $price = DB::table('plan_prices')->where(['plan_id' => $planId, 'currency' => $this->currency, 'cycle' => 'monthly'])->orderByDesc('effective_from')->first(['id', 'amount']);
        if ($price) {
            $periodStart = $this->now->startOfMonth();
            DB::table('subscriptions')->insert([
                'id' => strtolower((string) Str::ulid()), 'service_id' => $id, 'organization_id' => $this->orgId, 'plan_price_id' => $price->id, 'cycle' => 'monthly',
                'currency' => $this->currency, 'amount' => $price->amount, 'status' => $status === 'suspended' ? 'past_due' : 'active',
                'current_period_start' => $periodStart, 'current_period_end' => $periodStart->addMonth(), 'next_due_at' => $periodStart->addMonth(),
                'auto_renew' => true, 'created_at' => $created, 'updated_at' => $created,
            ]);
        }

        return $id;
    }

    private function domains(): void
    {
        $product = DB::table('plans as pl')->join('products as p', 'p.id', '=', 'pl.product_id')->where('p.slug', 'domain-registration')->first(['pl.id', 'pl.product_id']);
        $list = [['nelsis-demo'.$this->sfx.'.com', '.com', 320, true], ['nelsis-demo'.$this->sfx.'.net', '.net', 21, false], ['demo-shop'.$this->sfx.'.xyz', '.xyz', 48, true], ['old-campaign'.$this->sfx.'.com', '.com', -6, false]];
        foreach ($list as $i => [$fqdn, $tld, $days, $autoRenew]) {
            $tldId = DB::table('tlds')->where('tld', $tld)->value('id');
            if (! $tldId) {
                continue;
            }
            $serviceId = $this->service($product->product_id, $product->id, $days < 0 ? 'suspended' : 'active', $fqdn, $this->now->subYears(1)->addDays($days), null, $days < 0 ? 'overdue' : null);
            $domainId = strtolower((string) Str::ulid());
            DB::table('domains')->insert([
                'id' => $domainId, 'service_id' => $serviceId, 'organization_id' => $this->orgId, 'fqdn' => $fqdn, 'tld_id' => $tldId, 'registrar_ref' => null,
                'status' => $days < 0 ? 'expired' : ($days < 30 ? 'expiring' : 'active'), 'registered_at' => $this->now->subYears(1)->addDays($days),
                'expires_at' => $this->now->addDays($days), 'auto_renew' => $autoRenew, 'locked' => true, 'privacy' => $i % 2 === 0,
                'nameservers' => json_encode(['ns1.nelsis.cloud', 'ns2.nelsis.cloud']), 'created_at' => $this->now, 'updated_at' => $this->now,
            ]);
            DB::table('domain_contacts')->insert(['id' => strtolower((string) Str::ulid()), 'domain_id' => $domainId, 'role' => 'registrant', 'name' => 'Demo Registrant',
                'organization' => 'Demo Co', 'email' => 'registrant@example.com', 'phone' => '+880.1700000000', 'line1' => 'Demo street 1', 'city' => 'Dhaka', 'country_code' => 'BD',
                'created_at' => $this->now, 'updated_at' => $this->now]);
            $this->ids['domain_'.$i] = $domainId;
            if ($i < 2) {
                $zoneId = strtolower((string) Str::ulid());
                DB::table('dns_zones')->insert(['id' => $zoneId, 'organization_id' => $this->orgId, 'domain_id' => $domainId, 'name' => $fqdn, 'status' => 'pending', 'created_at' => $this->now, 'updated_at' => $this->now]);
                $records = [['NS', '@', 'ns1.nelsis.cloud', null], ['NS', '@', 'ns2.nelsis.cloud', null], ['A', '@', '203.0.113.10', null], ['A', 'www', '203.0.113.10', null],
                    ['AAAA', '@', '2001:db8::10', null], ['MX', '@', 'mx1.mail.nelsis.cloud', 10], ['MX', '@', 'mx2.mail.nelsis.cloud', 20],
                    ['TXT', '@', 'v=spf1 include:_spf.mail.nelsis.cloud -all', null], ['CNAME', 'shop', 'demo-shop'.$this->sfx.'.xyz', null], ['CAA', '@', '0 issue "letsencrypt.org"', null]];
                foreach ($records as [$type, $name, $content, $prio]) {
                    DB::table('dns_records')->insert(['id' => strtolower((string) Str::ulid()), 'dns_zone_id' => $zoneId, 'type' => $type, 'name' => $name, 'content' => $content,
                        'ttl' => 3600, 'priority' => $prio, 'created_at' => $this->now, 'updated_at' => $this->now]);
                }
                $this->ids['zone_'.$i] = $zoneId;
            }
        }
    }

    private function email(): void
    {
        $id = strtolower((string) Str::ulid());
        DB::table('mail_domains')->insert(['id' => $id, 'service_id' => $this->ids['service_email'], 'organization_id' => $this->orgId, 'domain' => 'nelsis-demo'.$this->sfx.'.com',
            'dkim_selector' => 'nc1', 'spf_status' => 'ok', 'dkim_status' => 'ok', 'dmarc_status' => 'missing', 'verified_at' => $this->now->subMonths(6),
            'created_at' => $this->now, 'updated_at' => $this->now]);
        foreach (['info', 'sales', 'support', 'billing', 'rahim', 'karim'] as $i => $local) {
            DB::table('mailboxes')->insert(['id' => strtolower((string) Str::ulid()), 'mail_domain_id' => $id, 'local_part' => $local, 'quota_mb' => $i < 2 ? 10240 : 5120,
                'status' => 'active', 'created_at' => $this->now, 'updated_at' => $this->now]);
        }
        $this->ids['mail_domain'] = $id;
    }

    /** 12 paid monthly invoices with payments, one open invoice due soon and one overdue. */
    private function billing(Organization $org): void
    {
        $entity = BillingEntity::query()->findOrFail($this->ids['entity']);
        $subs = DB::table('subscriptions as sub')->join('services as s', 's.id', '=', 'sub.service_id')->join('plans as pl', 'pl.id', '=', 's.plan_id')
            ->where('sub.organization_id', $this->orgId)->get(['sub.service_id', 'sub.amount', 's.created_at', 's.label', 'pl.name as plan']);
        for ($m = 12; $m >= 0; $m--) {
            $start = $this->now->startOfMonth()->subMonths($m);
            $lines = $subs->filter(fn ($s) => CarbonImmutable::parse($s->created_at)->lessThanOrEqualTo($start->endOfMonth()));
            if ($lines->isEmpty()) {
                continue;
            }
            $status = $m === 0 ? 'unpaid' : 'paid';
            $due = $m === 0 ? $this->now->addDays(5) : $start->addDays(7);
            $id = $this->invoice($entity, $org, $start, $due, $status, $lines->all());
            $this->ids['invoice_'.$m] = $id;
        }
        // An overdue invoice for the suspended dedicated server.
        $dedicated = $subs->firstWhere('service_id', $this->ids['service_dedicated']);
        $this->ids['invoice_overdue'] = $this->invoice($entity, $org, $this->now->startOfMonth()->subMonth()->addDays(14), $this->now->subDays(10), 'overdue', [$dedicated]);
    }

    /** @param list<object> $lines */
    private function invoice(BillingEntity $entity, Organization $org, CarbonImmutable $issued, CarbonImmutable $due, string $status, array $lines): string
    {
        $cur = $this->currency;
        $subtotal = MoneyMath::zero($cur);
        $tax = MoneyMath::zero($cur);
        $rows = [];
        foreach ($lines as $l) {
            $amount = MoneyMath::of($l->amount, $cur);
            $lineTax = MoneyMath::of(MoneyMath::toDecimalString(MoneyMath::rounded(MoneyMath::percentOf($amount, '15'))), $cur);
            $subtotal = $subtotal->plus($amount);
            $tax = $tax->plus($lineTax);
            $rows[] = [$l, $amount, $lineTax];
        }
        $total = $subtotal->plus($tax);
        $id = strtolower((string) Str::ulid());
        $number = app(InvoiceNumberAllocator::class)->next($entity, (int) $issued->format('Y'));
        $paid = $status === 'paid';
        DB::table('invoices')->insert([
            // Inserted as a draft so its lines can be added; issued invoices are immutable (database trigger).
            'id' => $id, 'billing_entity_id' => $entity->id, 'organization_id' => $this->orgId, 'number' => $number, 'status' => 'draft', 'currency' => $cur, 'kind' => 'renewal',
            'subtotal' => MoneyMath::toDecimalString($subtotal), 'tax_total' => MoneyMath::toDecimalString($tax), 'total' => MoneyMath::toDecimalString($total),
            'amount_paid' => $paid ? MoneyMath::toDecimalString($total) : '0', 'billing_address' => json_encode(['name' => $org->name, 'city' => 'Dhaka', 'country_code' => 'BD']),
            'issued_at' => $issued, 'due_at' => $due, 'paid_at' => $paid ? $issued->addDays(3) : null, 'created_at' => $issued, 'updated_at' => $issued,
        ]);
        foreach ($rows as [$l, $amount, $lineTax]) {
            DB::table('invoice_lines')->insert([
                'id' => strtolower((string) Str::ulid()), 'invoice_id' => $id, 'service_id' => $l->service_id, 'description' => ($l->label ?? $l->plan).' — monthly',
                'period_start' => $issued->startOfMonth(), 'period_end' => $issued->startOfMonth()->addMonth(), 'quantity' => '1', 'currency' => $cur,
                'unit_amount' => MoneyMath::toDecimalString($amount), 'tax_rate_percent' => '15', 'tax_amount' => MoneyMath::toDecimalString($lineTax),
                'total' => MoneyMath::toDecimalString($amount->plus($lineTax)), 'created_at' => $issued, 'updated_at' => $issued,
            ]);
        }
        DB::table('invoices')->where('id', $id)->update(['status' => $status]);
        // Demo books stay balanced: the invoice and its payment are posted like real ones.
        $ledger = app(LedgerPoster::class);
        $invoiceModel = Invoice::query()->findOrFail($id);
        $ledger->post('invoice.issued', $cur, array_values(array_filter([['account' => '1100', 'debit' => $total], ['account' => '4000', 'credit' => $subtotal],
            $tax->isPositive() ? ['account' => '2200', 'credit' => $tax] : null])), 'invoice.issued:'.$id, "Invoice {$number} (demo)", $invoiceModel, $this->orgId);
        if ($paid) {
            $paymentId = strtolower((string) Str::ulid());
            DB::table('payments')->insert([
                'id' => $paymentId, 'organization_id' => $this->orgId, 'payment_gateway_id' => $this->ids['gateway'], 'gateway_txn_id' => 'DEMO-'.Str::upper(Str::random(10)),
                'status' => 'succeeded', 'currency' => $cur, 'amount' => MoneyMath::toDecimalString($total), 'method' => 'bank_transfer', 'idempotency_key' => 'demo:'.$paymentId,
                'verified_at' => $issued->addDays(3), 'verification_method' => 'recorded', 'created_at' => $issued->addDays(3), 'updated_at' => $issued->addDays(3),
            ]);
            DB::table('payment_allocations')->insert(['id' => strtolower((string) Str::ulid()), 'payment_id' => $paymentId, 'invoice_id' => $id, 'currency' => $cur,
                'amount' => MoneyMath::toDecimalString($total), 'created_at' => $issued->addDays(3), 'updated_at' => $issued->addDays(3)]);
            $ledger->post('payment.received', $cur, [['account' => '1010', 'debit' => $total], ['account' => '1100', 'credit' => $total]],
                'payment.received:'.$paymentId, "Payment for {$number} (demo)", $invoiceModel, $this->orgId);
        }

        return $id;
    }

    /** Wallet with top-ups and a payout, posted through the double-entry ledger (receivables untouched, so the books reconcile). */
    private function wallet(): void
    {
        $walletId = strtolower((string) Str::ulid());
        DB::table('wallets')->insert(['id' => $walletId, 'organization_id' => $this->orgId, 'currency' => $this->currency, 'balance' => '0', 'status' => 'active', 'created_at' => $this->now, 'updated_at' => $this->now]);
        $poster = app(LedgerPoster::class);
        $balance = MoneyMath::zero($this->currency);
        foreach ([['wallet.top_up', '5000', 'Wallet top-up (demo)', 'credit'], ['wallet.payout', '1150', 'Paid out to bank (demo)', 'debit'], ['wallet.top_up', '2000', 'Wallet top-up (demo)', 'credit']] as $i => [$type, $amount, $desc, $side]) {
            $money = MoneyMath::of($amount, $this->currency);
            $lines = $side === 'credit'
                ? [['account' => '1000', 'debit' => $money], ['account' => '2000', 'credit' => $money, 'wallet_id' => $walletId]]
                : [['account' => '2000', 'debit' => $money, 'wallet_id' => $walletId], ['account' => '1000', 'credit' => $money]];
            $poster->post($type, $this->currency, $lines, 'demo:'.$walletId.':'.$i, $desc, organizationId: $this->orgId);
            $balance = $side === 'credit' ? $balance->plus($money) : $balance->minus($money);
        }
        DB::table('wallets')->where('id', $walletId)->update(['balance' => MoneyMath::toDecimalString($balance)]);
        $this->ids['wallet'] = $walletId;
    }

    private function tickets(User $owner): void
    {
        $agent = StaffUser::query()->firstOrCreate(['email' => 'demo.agent@nelsis.invalid'], ['name' => 'Ayesha Demo-Agent', 'password' => Str::random(40), 'has_password' => false, 'status' => 'active']);
        $support = DB::table('support_departments')->where('slug', 'support')->value('id');
        $billing = DB::table('support_departments')->where('slug', 'billing')->value('id');
        $tickets = [
            ['Website slow after migration', $support, 'awaiting_customer', 'high', $this->ids['service_hosting'], [
                ['u', 'Since we moved the site yesterday, pages take 6–8 seconds to load.'],
                ['s', 'Thanks for the report. We enabled OPcache on your account. Could you check again and tell us if it is faster?'],
                ['n', 'Internal: OPcache was disabled after migration.']]],
            ['Request reverse DNS for web-01', $support, 'awaiting_staff', 'normal', $this->ids['service_vps1'], [['u', 'Please set rDNS for 203.0.113.11 to mail.nelsis-demo.com.']]],
            ['Invoice address change', $billing, 'closed', 'low', null, [['u', 'Please update our billing address on future invoices.'], ['s', 'Done — future invoices will use the new address.']]],
        ];
        foreach ($tickets as $i => [$subject, $dept, $status, $prio, $serviceId, $messages]) {
            $id = strtolower((string) Str::ulid());
            $created = $this->now->subDays(3 - $i)->subHours($i * 5);
            DB::table('tickets')->insert(['id' => $id, 'number' => 'T-DEMO-'.Str::upper(Str::random(5)), 'organization_id' => $this->orgId, 'opened_by' => $owner->id, 'department_id' => $dept,
                'service_id' => $serviceId, 'subject' => $subject, 'status' => $status, 'priority' => $prio, 'channel' => 'portal', 'assigned_to' => $agent->id,
                'closed_at' => $status === 'closed' ? $created->addDay() : null, 'created_at' => $created, 'updated_at' => $created->addHours(count($messages))]);
            foreach ($messages as $j => [$who, $body]) {
                DB::table('ticket_messages')->insert(['id' => strtolower((string) Str::ulid()), 'ticket_id' => $id,
                    'author_type' => $who === 'u' ? $owner->getMorphClass() : $agent->getMorphClass(), 'author_id' => $who === 'u' ? $owner->id : $agent->id,
                    'body' => $body, 'internal' => $who === 'n', 'created_at' => $created->addHours($j), 'updated_at' => $created->addHours($j)]);
            }
            $this->ids['ticket_'.$i] = $id;
        }
    }

    /** 30 days of 2-hourly samples, shaped like real traffic (daily cycle plus noise). Labelled demo by the data source. */
    private function usage(): void
    {
        $series = [
            'vps1' => ['cpu_percent' => [22, 18], 'ram_used_mb' => [2300, 600], 'disk_used_gb' => [31, 2], 'bandwidth_mbps' => [14, 12]],
            'vps2' => ['cpu_percent' => [4, 3], 'ram_used_mb' => [900, 200], 'disk_used_gb' => [22, 1], 'bandwidth_mbps' => [1, 1]],
            'vds' => ['cpu_percent' => [38, 20], 'ram_used_mb' => [21000, 3000], 'disk_used_gb' => [180, 8], 'bandwidth_mbps' => [40, 30]],
            'gpu' => ['cpu_percent' => [55, 30], 'gpu_percent' => [71, 25], 'ram_used_mb' => [90000, 20000], 'disk_used_gb' => [610, 20], 'bandwidth_mbps' => [25, 20]],
            'hosting' => ['disk_used_mb' => [18000, 300], 'bandwidth_mbps' => [6, 5]],
            'email' => ['storage_used_mb' => [14200, 400]],
        ];
        $rows = [];
        $seed = crc32($this->orgId);
        foreach ($series as $key => $metrics) {
            $serviceId = $this->ids['service_'.$key];
            foreach ($metrics as $metric => [$base, $swing]) {
                for ($h = 30 * 24; $h >= 0; $h -= 2) {
                    $t = $this->now->subHours($h)->startOfHour();
                    $daily = sin(($t->hour - 8) / 24 * 2 * M_PI);
                    $noise = ((($seed + $h * 31 + crc32($metric)) % 1000) / 1000 - 0.5) * 0.3;
                    $trend = str_contains($metric, 'disk') || str_contains($metric, 'storage') ? (30 * 24 - $h) / (30 * 24) : $daily + $noise;
                    $value = max(0, $base + $swing * $trend);
                    if (str_ends_with($metric, '_percent')) {
                        $value = min(100, $value);
                    }
                    $rows[] = ['id' => strtolower((string) Str::ulid()), 'service_id' => $serviceId, 'metric' => $metric, 'value' => number_format($value, 2, '.', ''), 'sampled_at' => $t, 'created_at' => $this->now];
                    if (count($rows) >= 1000) {
                        DB::table('usage_samples')->insert($rows);
                        $rows = [];
                    }
                }
            }
        }
        if ($rows) {
            DB::table('usage_samples')->insert($rows);
        }
    }
}
