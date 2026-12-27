<?php

declare(strict_types=1);

use App\Core\Support\Money\MoneyMath;
use App\Modules\Billing\Models\BillingEntity;
use App\Modules\Billing\Models\CreditNote;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Notifications\InvoiceIssued;
use App\Modules\Billing\Services\FxRates;
use App\Modules\Billing\Services\InvoiceNumberAllocator;
use App\Modules\Billing\Services\InvoiceService;
use App\Modules\Pricing\Models\ExchangeRate;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Notification::fake();
    $this->seed(DemoContentSeeder::class);
    config(['nelsis.portal_url' => 'http://localhost:3000']);
    foreach (['auth', 'cart', 'checkout', 'payments'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }
    $this->c = ordCustomer();
});

function manualInvoice(array $c, array $extra = [], ?string $key = null, ?array $staff = null): TestResponse
{
    $staff ??= ordStaff('billing');

    return test()->postJson(api('staff/billing/invoices'), array_merge([
        'organization_id' => $c['org']->id, 'currency' => 'BDT', 'due_days' => 10, 'notes' => 'Migration help',
        'lines' => [['description' => 'Server migration', 'quantity' => 2, 'unit_amount' => '1500.00'], ['description' => 'Consulting', 'quantity' => 1, 'unit_amount' => '999.99', 'revenue_account' => '4300']],
    ], $extra), $staff['h'] + ['Idempotency-Key' => $key ?? Str::random(32)]);
}

it('issues a one-time invoice with number, customer snapshot, tax breakdown, ledger posting and email', function () {
    $id = manualInvoice($this->c)->assertCreated()->assertJsonPath('data.status', 'unpaid')->json('data.id');
    $inv = Invoice::query()->findOrFail($id);
    $year = now()->setTimezone(InvoiceNumberAllocator::timezone())->year;

    expect($inv->number)->toMatch("/^[A-Z]+-{$year}-\\d{6}$/")
        ->and($inv->kind)->toBe('one_time')
        ->and($inv->customer['organization'])->toBe($this->c['org']->legal_name ?: $this->c['org']->name)
        ->and($inv->due_at->isFuture())->toBeTrue()
        ->and((string) $inv->subtotal->getAmount())->toBe('3999.9900')
        ->and($inv->total->isGreaterThanOrEqualTo($inv->subtotal))->toBeTrue();

    $breakdown = InvoiceService::taxBreakdown($inv);
    expect(array_sum(array_column($breakdown, 'tax_minor')))->toBe(MoneyMath::toMinor($inv->tax_total));

    expect(billLedgerCount('invoice.issued'))->toBe(1);
    Notification::assertSentOnDemand(InvoiceIssued::class);
    expect($inv->refresh()->sent_at)->not->toBeNull();
    billAssertBooksBalance();

    // The customer sees it, downloads the PDF, and another organisation cannot.
    $this->getJson(billPortal($this->c, "invoices/{$id}"), ordH($this->c))->assertOk()
        ->assertJsonPath('data.kind', 'one_time')->assertJsonCount(2, 'data.lines')->assertJsonPath('data.can_manage', true);
    $pdf = $this->get(billPortal($this->c, "invoices/{$id}/pdf"), ordH($this->c))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(substr((string) $pdf->getContent(), 0, 5))->toBe('%PDF-')->and((string) $pdf->getContent())->toContain('%%EOF');
    $other = ordCustomer();
    $this->get(billPortal($other, "invoices/{$id}/pdf"), ordH($other))->assertNotFound();
});

it('never edits an issued invoice: the database refuses changes, line inserts and deletes', function () {
    $inv = Invoice::query()->findOrFail(manualInvoice($this->c)->json('data.id'));
    // Each attempt runs in its own savepoint, so a refusal does not hide the next one.
    $refused = fn (callable $q) => expect(fn () => DB::transaction($q))->toThrow(QueryException::class);
    $refused(fn () => DB::table('invoices')->where('id', $inv->id)->update(['total' => '1.0000']));
    $refused(fn () => DB::table('invoices')->where('id', $inv->id)->update(['status' => 'draft']));
    $refused(fn () => DB::table('invoices')->where('id', $inv->id)->update(['number' => 'X-1']));
    $refused(fn () => DB::table('invoice_lines')->where('invoice_id', $inv->id)->update(['unit_amount' => '1.0000']));
    $refused(fn () => DB::table('invoice_lines')->insert(['id' => strtolower((string) Str::ulid()), 'invoice_id' => $inv->id, 'description' => 'Sneaky', 'quantity' => 1, 'unit_amount' => '1', 'currency' => 'BDT', 'tax_amount' => '0', 'total' => '1', 'created_at' => now(), 'updated_at' => now()]));
    $refused(fn () => DB::table('invoice_lines')->where('invoice_id', $inv->id)->delete());
    $refused(fn () => DB::table('invoices')->where('id', $inv->id)->delete());
    $refused(fn () => DB::table('ledger_entries')->limit(1)->update(['debit' => '0']));
    // Status and payment fields still move: that is how an invoice gets paid.
    DB::table('invoices')->where('id', $inv->id)->update(['status' => 'overdue']);
    expect(Invoice::query()->find($inv->id)->status)->toBe('overdue');
});

it('creates no duplicate invoice for a repeated request and numbers invoices without gaps', function () {
    $key = Str::random(32);
    $staff = ordStaff('billing');
    $first = manualInvoice($this->c, [], $key, $staff)->assertCreated()->json('data.id');
    app('auth')->forgetGuards();
    manualInvoice($this->c, [], $key, $staff)->assertCreated()->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('data.id', $first);
    $second = manualInvoice($this->c)->json('data.id');
    expect(Invoice::query()->where('organization_id', $this->c['org']->id)->where('kind', 'one_time')->count())->toBe(2);

    $n1 = (int) substr((string) Invoice::query()->find($first)->number, -6);
    $n2 = (int) substr((string) Invoice::query()->find($second)->number, -6);
    expect($n2)->toBe($n1 + 1);

    // The service itself is idempotent by key too.
    $svc = app(InvoiceService::class);
    $a = $svc->draft($this->c['org'], 'BDT', ['kind' => 'one_time', 'idempotency_key' => 'k-1']);
    $b = $svc->draft($this->c['org'], 'BDT', ['kind' => 'one_time', 'idempotency_key' => 'k-1']);
    expect($a->id)->toBe($b->id);
});

it('corrects with credit notes and reversals, never by editing', function () {
    $id = manualInvoice($this->c)->json('data.id');
    $inv = Invoice::query()->findOrFail($id);
    $total = MoneyMath::toMinor($inv->total);
    $staff = ordStaff('billing');

    $this->postJson(api("staff/billing/invoices/{$id}/credit-notes"), ['amount_minor' => $total + 1, 'reason' => 'Too much credit', 'applied_to' => 'invoice_balance'], $staff['h'] + ['Idempotency-Key' => Str::random(32)])
        ->assertStatus(422);
    $this->postJson(api("staff/billing/invoices/{$id}/credit-notes"), ['amount_minor' => 100000, 'reason' => 'Goodwill for downtime', 'applied_to' => 'invoice_balance'], ordStaff('billing')['h'] + ['Idempotency-Key' => Str::random(32)])
        ->assertOk()->assertJsonPath('data.credited_minor', 100000)->assertJsonPath('data.balance_minor', $total - 100000);

    $note = CreditNote::query()->where('invoice_id', $id)->firstOrFail();
    expect($note->number)->toStartWith('CN-')->and(MoneyMath::toMinor($note->total))->toBe(100000)
        ->and(fn () => DB::transaction(fn () => DB::table('credit_notes')->where('id', $note->id)->update(['total' => '1'])))->toThrow(QueryException::class);
    $this->get(billPortal($this->c, "credit-notes/{$note->id}/pdf"), ordH($this->c))->assertOk()->assertHeader('Content-Type', 'application/pdf');

    // A credited invoice cannot be voided; a fresh one can, and the void is a reversing entry.
    $this->postJson(api("staff/billing/invoices/{$id}/void"), ['reason' => 'Raised in error'], ordStaff('billing')['h'])->assertStatus(409);
    $fresh = manualInvoice($this->c)->json('data.id');
    $this->postJson(api("staff/billing/invoices/{$fresh}/void"), ['reason' => 'Raised in error'], ordStaff('billing')['h'])->assertOk()->assertJsonPath('data.status', 'void');
    $original = DB::table('ledger_transactions')->where(['reference_id' => $fresh, 'type' => 'invoice.issued'])->value('id');
    expect(DB::table('ledger_transactions')->where('reverses_transaction_id', $original)->count())->toBe(1);
    billAssertBooksBalance();
});

it('credits the wallet with a credit note applied to the wallet', function () {
    $id = manualInvoice($this->c)->json('data.id');
    $this->postJson(api("staff/billing/invoices/{$id}/credit-notes"), ['amount_minor' => 50000, 'reason' => 'Service credit for outage', 'applied_to' => 'wallet'], ordStaff('billing')['h'] + ['Idempotency-Key' => Str::random(32)])
        ->assertOk();
    expect((string) DB::table('wallets')->where(['organization_id' => $this->c['org']->id, 'currency' => 'BDT'])->value('balance'))->toBe('500.0000');
    billAssertBooksBalance();
});

it('lets customers pay a non-order invoice online and marks it paid only after verification', function () {
    $id = manualInvoice($this->c)->json('data.id');
    $detail = $this->getJson(api("organizations/{$this->c['org']->id}/billing/invoices/{$id}"), ordH($this->c))->json('data');
    expect(collect($detail['payment_methods'])->pluck('code'))->toContain('sandbox');

    $start = $this->postJson(billPortal($this->c, "invoices/{$id}/pay"), ['method' => 'sandbox', 'return_url' => 'http://localhost:3000/account/billing/invoices/'.$id], billH($this->c))->assertOk();
    expect(Invoice::query()->find($id)->status)->toBe('unpaid'); // a redirect alone never pays

    ordSandbox($start->json('data.next.url'), 'approve')->assertOk();
    $this->postJson(billPortal($this->c, "invoices/{$id}/payments/{$start->json('data.payment.id')}/check"), [], ordH($this->c))->assertOk()
        ->assertJsonPath('data.payment.status', 'succeeded')->assertJsonPath('data.invoice.status', 'paid');

    // Paying again is refused rather than charged twice.
    $this->postJson(billPortal($this->c, "invoices/{$id}/pay"), ['method' => 'sandbox', 'return_url' => 'http://localhost:3000/x'], billH($this->c))->assertStatus(409);
    expect(DB::table('payments')->where(['invoice_id' => $id, 'status' => 'succeeded'])->count())->toBe(1);
    billAssertBooksBalance();
});

it('refunds an invoice payment through four-eyes approval with a refund credit note', function () {
    $id = manualInvoice($this->c)->json('data.id');
    billCredit($this->c['org'], 1_000_000);
    $start = $this->postJson(billPortal($this->c, "invoices/{$id}/pay"), ['method' => 'wallet', 'return_url' => 'http://localhost:3000/x'], billH($this->c))->assertOk();
    expect(Invoice::query()->find($id)->status)->toBe('paid');

    $payment = $start->json('data.payment.id');
    $requester = ordStaff('billing');
    $this->postJson(api("staff/billing/invoices/{$id}/refunds"), ['payment_id' => $payment, 'amount_minor' => 100000, 'reason' => 'Customer overpaid', 'destination' => 'wallet'], $requester['h'])->assertOk();
    $refund = DB::table('refunds')->where('payment_id', $payment)->value('id');
    // The requester cannot approve their own refund.
    $this->postJson(api("staff/billing/invoices/{$id}/refunds/{$refund}/decision"), ['decision' => 'approve'], $this->bearer($this->staffToken($requester['staff'])))->assertStatus(403);
    $this->postJson(api("staff/billing/invoices/{$id}/refunds/{$refund}/decision"), ['decision' => 'approve'], ordStaff('super-admin')['h'])->assertOk();

    $note = CreditNote::query()->where('refund_id', $refund)->firstOrFail();
    expect($note->kind)->toBe('refund')->and(MoneyMath::toMinor($note->total))->toBe(100000);
    billAssertBooksBalance();
});

it('numbers invoices by the billing-timezone year at the new-year boundary', function () {
    config(['nelsis.billing.timezone' => 'Asia/Dhaka']);
    $entity = BillingEntity::query()->firstOrFail();
    $this->travelTo(CarbonImmutable::parse('2026-12-31 18:30:00', 'UTC')); // 00:30 on 1 January in Dhaka
    expect(app(InvoiceNumberAllocator::class)->next($entity))->toContain('-2027-');
    $this->travelTo(CarbonImmutable::parse('2026-12-31 17:59:00', 'UTC'));
    expect(app(InvoiceNumberAllocator::class)->next($entity))->toContain('-2026-')
        ->and(app(InvoiceNumberAllocator::class)->next($entity, null, 'credit_note'))->toStartWith('CN-');

    config(['nelsis.billing.timezone' => 'Not/AZone']);
    expect(InvoiceNumberAllocator::timezone())->toBe('UTC');
});

it('converts with direct and inverse exchange rates and never guesses a missing one', function () {
    ExchangeRate::query()->create(['base_currency' => 'USD', 'quote_currency' => 'BDT', 'rate' => '120', 'source' => 'manual', 'fetched_at' => now()->subDay()]);
    expect(FxRates::convert('10.00', 'USD', 'BDT'))->toStartWith('1200')
        ->and(FxRates::convert('1200', 'BDT', 'USD'))->toStartWith('10')
        ->and(FxRates::rate('USD', 'BDT', now()->subWeek()))->toBeNull() // no rate was known then
        ->and(FxRates::rate('EUR', 'BDT'))->toBeNull();

    $this->postJson(api('staff/billing/exchange-rates'), ['base' => 'USD', 'quote' => 'USD', 'rate' => 1], ordStaff('super-admin')['h'])->assertStatus(422);
    $this->postJson(api('staff/billing/exchange-rates'), ['base' => 'USD', 'quote' => 'BDT', 'rate' => 121.5, 'note' => 'Bank rate'], ordStaff('super-admin')['h'])->assertOk();
    expect(FxRates::rate('USD', 'BDT'))->toStartWith('121.5');
});
