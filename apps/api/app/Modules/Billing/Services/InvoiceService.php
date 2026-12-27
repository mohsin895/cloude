<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Core\Exceptions\ApiException;
use App\Core\Support\Money\MoneyMath;
use App\Modules\Billing\Jobs\DeliverInvoice;
use App\Modules\Billing\Models\BillingEntity;
use App\Modules\Billing\Models\CreditNote;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Billing\Models\LedgerTransaction;
use App\Modules\Companies\Models\Organization;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Pricing\Services\Minor;
use App\Modules\Pricing\Services\TaxResolver;
use App\Modules\Wallets\Models\Wallet;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Every invoice goes draft → issued, and issued invoices never change (the database enforces it).
 *
 *  draft()       creates the draft, or returns the existing invoice with the same idempotency key —
 *                the guard against duplicate renewal, usage and recurring invoices.
 *  addLine()     prices tax per line from the customer's country and the line's tax class.
 *  issue()       totals from the lines, allocates the number, snapshots the customer and FX rate, posts
 *                receivable / revenue / tax payable, and queues the PDF and email.
 *  void()        only for invoices with nothing paid or credited; posts a reversing entry.
 *  creditNote()  the correction for an issued invoice: a numbered document plus balanced entries.
 */
final class InvoiceService
{
    public const REVENUE = ['hosting' => '4000', 'server' => '4000', 'gpu' => '4000', 'domain' => '4100', 'email' => '4200', 'addon' => '4200', 'ssl' => '4200', 'service' => '4300'];

    public function __construct(
        private readonly InvoiceNumberAllocator $numbers,
        private readonly LedgerPoster $ledger,
        private readonly TaxResolver $tax,
    ) {}

    /**
     * @param  array{kind?:string, idempotency_key?:?string, subscription_id?:?string, order_id?:?string, period_start?:?CarbonImmutable,
     *               period_end?:?CarbonImmutable, notes?:?string, created_by?:?string, recurring_template_id?:?string}  $attrs
     */
    public function draft(Organization $org, string $currency, array $attrs = []): Invoice
    {
        $key = $attrs['idempotency_key'] ?? null;
        if ($key && ($existing = Invoice::query()->where('idempotency_key', $key)->first())) {
            return $existing;
        }
        $entity = OrderInvoicer::entity();

        return Invoice::query()->create([
            'billing_entity_id' => $entity->id, 'organization_id' => $org->id, 'status' => 'draft', 'currency' => strtoupper($currency),
            'subtotal' => '0', 'tax_total' => '0', 'total' => '0', 'amount_paid' => '0', 'amount_credited' => '0',
            'kind' => $attrs['kind'] ?? 'one_time', 'idempotency_key' => $key, 'subscription_id' => $attrs['subscription_id'] ?? null,
            'order_id' => $attrs['order_id'] ?? null, 'period_start' => $attrs['period_start'] ?? null, 'period_end' => $attrs['period_end'] ?? null,
            'notes' => $attrs['notes'] ?? null, 'created_by' => $attrs['created_by'] ?? null, 'recurring_template_id' => $attrs['recurring_template_id'] ?? null,
        ]);
    }

    /**
     * @param  array{description:string, quantity?:string|int, unit_amount:Money, kind?:string, tax_class?:?string, no_tax?:bool,
     *               period_start?:?CarbonImmutable, period_end?:?CarbonImmutable, service_id?:?string, subscription_id?:?string, revenue_account?:?string}  $line
     */
    public function addLine(Invoice $invoice, array $line): InvoiceLine
    {
        $cur = $invoice->currency;
        $qty = BigDecimal::of((string) ($line['quantity'] ?? '1'));
        if ($qty->isNegativeOrZero()) {
            throw ApiException::make('invoice.quantity', 'Quantity must be more than zero.', 422);
        }
        if ($line['unit_amount']->isNegative()) {
            throw ApiException::make('invoice.amount', 'Line amounts cannot be negative. Use a credit note to reduce what is owed.', 422);
        }
        $gross = Minor::of((string) $line['unit_amount']->getAmount()->multipliedBy($qty), $cur);
        $country = $invoice->billing_address['country'] ?? Organization::query()->whereKey($invoice->organization_id)->value('country_code');
        $rule = ($line['no_tax'] ?? false) ? null : $this->tax->rule($country ? (string) $country : null, null, $line['tax_class'] ?? 'standard');
        $rate = $rule ? (string) $rule->rate_percent : '0';
        $inclusive = (bool) ($rule->inclusive ?? false);
        $taxMinor = $rule && (float) $rate > 0 ? ($inclusive ? Minor::includedTax($gross, $rate, $cur) : Minor::percent($gross, $rate, $cur)) : 0;
        $net = $inclusive ? $gross - $taxMinor : $gross;

        return $invoice->lines()->create([
            'kind' => $line['kind'] ?? 'service', 'description' => mb_substr($line['description'], 0, 250), 'quantity' => (string) $qty, 'currency' => $cur,
            'unit_amount' => MoneyMath::toDecimalString($line['unit_amount']),
            'tax_rate_percent' => $rate, 'tax_name' => $rule ? $rule->name : null, 'tax_inclusive' => $inclusive,
            'tax_amount' => MoneyMath::toDecimalString(MoneyMath::fromMinor($taxMinor, $cur)),
            'total' => MoneyMath::toDecimalString(MoneyMath::fromMinor($net + $taxMinor, $cur)),
            'period_start' => $line['period_start'] ?? null, 'period_end' => $line['period_end'] ?? null,
            'service_id' => $line['service_id'] ?? null, 'subscription_id' => $line['subscription_id'] ?? null,
            'revenue_account' => ($line['kind'] ?? '') === 'deposit' ? null : ($line['revenue_account'] ?? '4300'),
        ]);
    }

    public function issue(Invoice $invoice, ?CarbonImmutable $dueAt = null, bool $deliver = true): Invoice
    {
        $issued = DB::transaction(function () use ($invoice, $dueAt) {
            /** @var Invoice $inv */
            $inv = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($inv->status !== 'draft') {
                return $inv; // already issued: issuing again changes nothing
            }
            $lines = $inv->lines()->get();
            if ($lines->isEmpty()) {
                throw ApiException::make('invoice.empty', 'An invoice needs at least one line.', 422);
            }
            $cur = $inv->currency;
            $tax = $lines->reduce(fn (Money $c, InvoiceLine $l) => $c->plus($l->tax_amount), MoneyMath::zero($cur));
            $total = $lines->reduce(fn (Money $c, InvoiceLine $l) => $c->plus($l->total), MoneyMath::zero($cur));
            $org = Organization::query()->findOrFail($inv->organization_id);
            $entity = BillingEntity::query()->findOrFail($inv->billing_entity_id);
            $address = $inv->billing_address ?? $this->address($org);
            $reporting = (string) config('nelsis.billing.reporting_currency');

            $inv->forceFill([
                'number' => $this->numbers->next($entity), 'status' => $total->isZero() ? 'paid' : 'unpaid', 'issued_at' => now(),
                'due_at' => $dueAt ?? now()->addDays(BillingPolicy::int('due_days')), 'paid_at' => $total->isZero() ? now() : null,
                'subtotal' => MoneyMath::toDecimalString($total->minus($tax)), 'tax_total' => MoneyMath::toDecimalString($tax), 'total' => MoneyMath::toDecimalString($total),
                'billing_address' => $address,
                'customer' => ['organization' => $org->legal_name ?: $org->name, 'tax_id' => $org->tax_id, 'email' => $org->billing_email ?: DB::table('users')->where('id', $org->owner_id)->value('email')],
                'fx_rate' => FxRates::rate($cur, $reporting), 'reporting_currency' => $reporting,
            ])->save();

            $this->post($inv);

            return $inv;
        });
        if ($deliver && $issued->status !== 'draft' && $issued->sent_at === null && $issued->total->isPositive()) {
            DB::afterCommit(fn () => DeliverInvoice::dispatch($issued->id));
        }

        return $issued;
    }

    /** Receivable against revenue (per line account) and tax payable. Deposits are posted when paid. */
    public function post(Invoice $inv): ?LedgerTransaction
    {
        if (! $inv->total->isPositive() || $inv->kind === 'deposit') {
            return null;
        }
        $cur = $inv->currency;
        $revenue = [];
        foreach ($inv->lines()->get() as $l) {
            $acct = $l->revenue_account ?: '4300';
            $revenue[$acct] = ($revenue[$acct] ?? MoneyMath::zero($cur))->plus($l->total->minus($l->tax_amount));
        }
        $lines = [['account' => '1100', 'debit' => $inv->total]];
        foreach ($revenue as $acct => $amount) {
            if ($amount->isPositive()) {
                $lines[] = ['account' => (string) $acct, 'credit' => $amount];
            }
        }
        if ($inv->tax_total->isPositive()) {
            $lines[] = ['account' => '2200', 'credit' => $inv->tax_total];
        }

        return $this->ledger->post('invoice.issued', $cur, $lines, 'invoice.issued:'.$inv->id, "Invoice {$inv->number}", $inv, $inv->organization_id);
    }

    public function void(Invoice $invoice, string $reason): Invoice
    {
        return DB::transaction(function () use ($invoice, $reason) {
            $inv = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($inv->status === 'void') {
                return $inv;
            }
            if ($inv->status === 'draft') {
                $inv->lines()->delete();
                $inv->delete();

                return $inv;
            }
            if ($inv->amount_paid->isPositive() || $inv->amount_credited->isPositive()) {
                throw ApiException::make('invoice.not_voidable', 'This invoice has payments or credits. Issue a credit note (and refund) instead of voiding it.', 409);
            }
            if ($tx = LedgerTransaction::query()->where('idempotency_key', 'invoice.issued:'.$inv->id)->first()) {
                $this->ledger->reverse($tx, "Invoice {$inv->number} voided: {$reason}", $inv);
            }
            $inv->forceFill(['status' => 'void', 'voided_at' => now()])->save();

            return $inv;
        });
    }

    /**
     * Reduce what is owed on an issued invoice, or give the customer account credit for it.
     *
     * @param  'invoice_balance'|'wallet'|'refund'  $appliedTo
     */
    public function creditNote(Invoice $invoice, int $amountMinor, string $reason, string $appliedTo, ?StaffUser $staff, string $kind = 'adjustment', ?string $refundId = null, ?string $key = null): CreditNote
    {
        return DB::transaction(function () use ($invoice, $amountMinor, $reason, $appliedTo, $staff, $kind, $refundId, $key) {
            if ($key && ($existing = CreditNote::query()->where('idempotency_key', $key)->first())) {
                return $existing;
            }
            /** @var Invoice $inv */
            $inv = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if (in_array($inv->status, ['draft', 'void'], true)) {
                throw ApiException::make('credit_note.invoice_state', 'Credit notes are only issued against issued invoices. Edit or delete the draft instead.', 409);
            }
            $cur = $inv->currency;
            $amount = MoneyMath::fromMinor($amountMinor, $cur);
            $credited = DB::table('credit_notes')->where('invoice_id', $inv->id)->sum('total');
            $creditable = $inv->total->minus(MoneyMath::of((string) ($credited ?: '0'), $cur));
            $open = $inv->total->minus($inv->amount_paid)->minus($inv->amount_credited);
            if (! $amount->isPositive() || $amount->isGreaterThan($creditable)) {
                throw ApiException::make('credit_note.amount', 'The credit is more than what is left to credit on this invoice.', 422);
            }
            if ($appliedTo === 'invoice_balance' && $amount->isGreaterThan($open)) {
                throw ApiException::make('credit_note.amount', 'The credit is more than the unpaid balance. Credit the rest to the account balance or refund it.', 422);
            }
            $tax = MoneyMath::of(MoneyMath::toDecimalString(MoneyMath::rounded($inv->total->isPositive()
                ? $inv->tax_total->multipliedBy($amount->getAmount(), RoundingMode::HalfUp)->dividedBy($inv->total->getAmount(), RoundingMode::HalfUp)
                : MoneyMath::zero($cur))), $cur);
            $net = $amount->minus($tax);
            $entity = BillingEntity::query()->findOrFail($inv->billing_entity_id);

            $note = CreditNote::query()->create([
                'invoice_id' => $inv->id, 'organization_id' => $inv->organization_id, 'number' => $this->numbers->next($entity, null, 'credit_note'),
                'reason' => $reason, 'currency' => $cur, 'subtotal' => MoneyMath::toDecimalString($net), 'tax_total' => MoneyMath::toDecimalString($tax),
                'total' => MoneyMath::toDecimalString($amount), 'issued_at' => now(), 'created_by' => $staff?->id, 'kind' => $kind, 'applied_to' => $appliedTo,
                'refund_id' => $refundId, 'idempotency_key' => $key,
            ]);

            if ($appliedTo !== 'refund') { // a refund posts its own entries when the money is sent
                $lines = array_values(array_filter([
                    $net->isPositive() ? ['account' => '4900', 'debit' => $net] : null,
                    $tax->isPositive() ? ['account' => '2200', 'debit' => $tax] : null,
                ]));
                if ($appliedTo === 'wallet') {
                    $wallet = Wallet::query()->where(['organization_id' => $inv->organization_id, 'currency' => $cur])->lockForUpdate()->first()
                        ?? Wallet::query()->create(['organization_id' => $inv->organization_id, 'currency' => $cur, 'balance' => '0', 'status' => 'active']);
                    $lines[] = ['account' => '2000', 'credit' => $amount, 'wallet_id' => $wallet->id];
                    $wallet->forceFill(['balance' => MoneyMath::toDecimalString($wallet->balance->plus($amount))])->save();
                } else {
                    $lines[] = ['account' => '1100', 'credit' => $amount];
                    $settled = $inv->amount_paid->plus($inv->amount_credited)->plus($amount);
                    $inv->forceFill(['amount_credited' => MoneyMath::toDecimalString($inv->amount_credited->plus($amount)),
                        'status' => $settled->isGreaterThanOrEqualTo($inv->total) ? 'paid' : $inv->status, 'paid_at' => $settled->isGreaterThanOrEqualTo($inv->total) ? now() : $inv->paid_at])->save();
                }
                $this->ledger->post('credit_note.issued', $cur, $lines, 'credit_note:'.$note->id, "Credit note {$note->number} for {$inv->number}", $note, $inv->organization_id);
            }

            return $note;
        });
    }

    /** Tax per name and rate, for invoices and PDFs. @return list<array{name:string, rate_percent:string, inclusive:bool, taxable_minor:int, tax_minor:int}> */
    public static function taxBreakdown(Invoice $inv): array
    {
        $groups = [];
        foreach ($inv->lines()->get() as $l) {
            if (! $l->tax_name && ! $l->tax_amount->isPositive()) {
                continue;
            }
            $key = ($l->tax_name ?? 'Tax').'|'.$l->tax_rate_percent.'|'.(int) $l->tax_inclusive;
            $groups[$key] ??= ['name' => $l->tax_name ?? 'Tax', 'rate_percent' => rtrim(rtrim((string) $l->tax_rate_percent, '0'), '.'), 'inclusive' => $l->tax_inclusive, 'taxable_minor' => 0, 'tax_minor' => 0];
            $groups[$key]['taxable_minor'] += MoneyMath::toMinor($l->total->minus($l->tax_amount));
            $groups[$key]['tax_minor'] += MoneyMath::toMinor($l->tax_amount);
        }

        return array_values($groups);
    }

    /** @return array<string, mixed> */
    private function address(Organization $org): array
    {
        $a = $org->addresses()->where('type', 'billing')->orderByDesc('is_default')->latest()->first();

        return array_filter([
            'name' => $org->legal_name ?: $org->name, 'tax_id' => $org->tax_id, 'line1' => $a?->line1, 'line2' => $a?->line2, 'city' => $a?->city,
            'region' => $a?->region, 'postal_code' => $a?->postal_code, 'country' => $a->country_code ?? $org->country_code,
        ], fn ($v) => $v !== null && $v !== '');
    }
}
