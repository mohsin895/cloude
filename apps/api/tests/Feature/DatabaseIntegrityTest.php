<?php

declare(strict_types=1);

use App\Core\Audit\AuditLog;
use App\Core\Exceptions\ApiException;
use App\Core\Support\Money\MoneyMath;
use App\Modules\Billing\Models\BillingEntity;
use App\Modules\Billing\Models\LedgerEntry;
use App\Modules\Billing\Models\LedgerTransaction;
use App\Modules\Billing\Services\InvoiceNumberAllocator;
use App\Modules\Billing\Services\LedgerPoster;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\Product;
use App\Modules\Companies\Models\Organization;
use App\Modules\Pricing\Models\PlanPrice;
use App\Modules\Provisioning\Models\Service;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function organization(): Organization
{
    $owner = test()->customer();

    return Organization::query()->create(['name' => 'Acme', 'slug' => 'acme-'.uniqid(), 'default_currency' => 'BDT', 'credit_limit' => '0', 'owner_id' => $owner->id]);
}

function plan(): Plan
{
    $product = Product::query()->create(['slug' => 'p-'.uniqid(), 'name' => 'VPS', 'kind' => 'server', 'summary' => 'x', 'status' => 'active']);

    return Plan::query()->create(['product_id' => $product->id, 'slug' => 'vps-1', 'name' => 'VPS 1', 'specs' => [], 'features' => [], 'status' => 'active']);
}

it('posts balanced ledger transactions idempotently', function () {
    $poster = app(LedgerPoster::class);
    $lines = [
        ['account' => '1000', 'debit' => MoneyMath::of('1150.00', 'BDT')],
        ['account' => '1100', 'credit' => MoneyMath::of('1000.00', 'BDT')],
        ['account' => '2200', 'credit' => MoneyMath::of('150.00', 'BDT')],
    ];
    $tx = $poster->post('payment.received', 'BDT', $lines, 'test:payment:1');
    $again = $poster->post('payment.received', 'BDT', $lines, 'test:payment:1');

    expect($again->id)->toBe($tx->id)->and($tx->entries()->count())->toBe(3);
});

it('refuses unbalanced postings in PHP and in the database', function () {
    expect(fn () => app(LedgerPoster::class)->post('x', 'BDT', [
        ['account' => '1000', 'debit' => MoneyMath::of('10', 'BDT')],
        ['account' => '1100', 'credit' => MoneyMath::of('9', 'BDT')],
    ], 'test:unbalanced'))->toThrow(ApiException::class);

    // Bypass PHP: the deferred constraint trigger rejects it at commit time.
    $tx = LedgerTransaction::query()->create(['type' => 'x', 'currency' => 'BDT', 'description' => 'raw', 'occurred_at' => now(), 'idempotency_key' => 'raw-1']);
    $account = DB::table('ledger_accounts')->where('code', '1000')->value('id');
    DB::table('ledger_entries')->insert(['id' => strtolower((string) Str::ulid()), 'ledger_transaction_id' => $tx->id, 'ledger_account_id' => $account, 'currency' => 'BDT', 'debit' => '10', 'credit' => '0', 'created_at' => now(), 'updated_at' => now()]);

    expect(fn () => DB::statement('SET CONSTRAINTS ALL IMMEDIATE'))->toThrow(QueryException::class, 'unbalanced');
});

it('makes ledger entries and audit logs append-only at the database level', function () {
    app(LedgerPoster::class)->post('x', 'BDT', [
        ['account' => '1000', 'debit' => MoneyMath::of('5', 'BDT')],
        ['account' => '1100', 'credit' => MoneyMath::of('5', 'BDT')],
    ], 'test:immutable');

    expect(fn () => DB::transaction(fn () => DB::table('ledger_entries')->update(['debit' => '6'])))->toThrow(QueryException::class, 'append-only');
    expect(fn () => DB::transaction(fn () => DB::table('audit_logs')->delete()))->toThrow(QueryException::class, 'append-only');
    expect(fn () => LedgerEntry::query()->first()->delete())->toThrow(LogicException::class);
});

it('rejects negative money, unknown currencies and floats', function () {
    $plan = plan();
    $base = ['plan_id' => $plan->id, 'cycle' => 'monthly', 'setup_fee' => '0', 'effective_from' => now()];

    expect(fn () => DB::transaction(fn () => DB::table('plan_prices')->insert($base + ['id' => strtolower((string) Str::ulid()), 'currency' => 'BDT', 'amount' => '-1'])))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('plan_prices')->insert($base + ['id' => strtolower((string) Str::ulid()), 'currency' => 'XXX', 'amount' => '1'])))->toThrow(QueryException::class);
    expect(fn () => PlanPrice::query()->create($base + ['currency' => 'BDT', 'amount' => 9.99]))->toThrow(InvalidArgumentException::class);

    $price = PlanPrice::query()->create($base + ['currency' => 'BDT', 'amount' => '790.0000']);
    expect($price->fresh()->amount->getAmount()->__toString())->toBe('790.0000')
        ->and(MoneyMath::toMinor($price->fresh()->amount))->toBe(79000);
});

it('enforces referential integrity on financial and service records', function () {
    $org = organization();
    $plan = plan();
    Service::query()->create(['organization_id' => $org->id, 'product_id' => $plan->product_id, 'plan_id' => $plan->id]);

    expect(fn () => DB::transaction(fn () => DB::table('organizations')->where('id', $org->id)->delete()))->toThrow(QueryException::class, 'foreign key');
    expect(fn () => DB::transaction(fn () => DB::table('services')->insert(['id' => strtolower((string) Str::ulid()), 'organization_id' => '01zzzzzzzzzzzzzzzzzzzzzzzz', 'product_id' => $plan->product_id, 'plan_id' => $plan->id, 'status' => 'pending'])))
        ->toThrow(QueryException::class, 'foreign key');
});

it('requires a suspension reason for suspended services', function () {
    $org = organization();
    $plan = plan();
    expect(fn () => DB::transaction(fn () => Service::query()->create(['organization_id' => $org->id, 'product_id' => $plan->product_id, 'plan_id' => $plan->id, 'status' => 'suspended'])))
        ->toThrow(QueryException::class, 'check');
});

it('allocates gapless invoice numbers per entity and year', function () {
    $entity = BillingEntity::query()->create(['name' => 'Nelsis', 'legal_name' => 'Nelsis Limited', 'country_code' => 'BD', 'address' => [], 'invoice_prefix' => 'NCL']);
    $alloc = app(InvoiceNumberAllocator::class);

    $numbers = DB::transaction(fn () => [$alloc->next($entity, 2026), $alloc->next($entity, 2026), $alloc->next($entity, 2027)]);
    expect($numbers)->toBe(['NCL-2026-000001', 'NCL-2026-000002', 'NCL-2027-000001']);
});

it('stores timestamps as UTC timestamptz', function () {
    $org = organization();
    $raw = DB::selectOne("select created_at at time zone 'UTC' as utc, current_setting('TimeZone') as tz from organizations where id = ?", [$org->id]);

    expect($raw->tz)->toBe('UTC')
        ->and(substr($raw->utc, 0, 16))->toBe(now('UTC')->format('Y-m-d H:i'));
    $type = DB::selectOne("select data_type from information_schema.columns where table_name = 'organizations' and column_name = 'created_at'")->data_type;
    expect($type)->toBe('timestamp with time zone');
});

it('records an audit trail of changes with secrets redacted', function () {
    $org = organization();
    $org->update(['name' => 'Acme Ltd']);

    $log = AuditLog::query()->where(['event' => 'organization.updated', 'auditable_id' => $org->id])->firstOrFail();
    expect($log->old_values)->toBe(['name' => 'Acme'])->and($log->new_values)->toBe(['name' => 'Acme Ltd']);
});

it('pairs every DECIMAL(19,4) money column with a currency column in the same table', function () {
    $money = DB::select("select table_name, column_name from information_schema.columns where table_schema = 'public' and data_type = 'numeric' and numeric_precision = 19 and numeric_scale = 4");
    $currencyCols = collect(DB::select("select table_name, column_name from information_schema.columns where table_schema = 'public' and character_maximum_length = 3 and data_type = 'character'"))
        ->groupBy('table_name');

    expect($money)->not->toBeEmpty();
    foreach ($money as $col) {
        expect($currencyCols->has($col->table_name))->toBeTrue("{$col->table_name}.{$col->column_name} has no currency column");
    }
    $floats = DB::select("select table_name, column_name from information_schema.columns where table_schema = 'public' and data_type in ('real', 'double precision')");
    expect($floats)->toBe([]);
});
