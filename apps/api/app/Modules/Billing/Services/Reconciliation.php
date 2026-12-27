<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Payments\Models\PaymentGateway;
use App\Modules\Payments\Models\ReconciliationRun;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reconciliation reports.
 *
 *  integrity()  checks the books against themselves and against the operational records:
 *               trial balance per currency, every transaction balanced, receivables (1100) per
 *               organisation against open invoices, each wallet's balance against its ledger account,
 *               verified payments against cash postings, and issued invoices against their postings.
 *  statement()  matches a payment provider's (or bank's) settlement statement against our verified
 *               payments: matched, amount mismatch, missing here, missing in the statement.
 */
final class Reconciliation
{
    /** @return array{generated_at:string, ok:bool, checks:list<array{key:string, label:string, ok:bool, detail:string, rows:list<array<string, mixed>>}>} */
    public function integrity(): array
    {
        $checks = [];

        $tb = DB::table('ledger_entries')->groupBy('currency')->selectRaw('currency, sum(debit)::text as debit, sum(credit)::text as credit')->get();
        $bad = $tb->filter(fn ($r) => BigDecimal::of($r->debit)->compareTo($r->credit) !== 0)->values();
        $checks[] = ['key' => 'trial_balance', 'label' => 'Trial balance: total debits equal total credits per currency', 'ok' => $bad->isEmpty(),
            'detail' => $tb->map(fn ($r) => "{$r->currency}: {$r->debit} / {$r->credit}")->implode('; ') ?: 'No entries yet.', 'rows' => $bad->map(fn ($r) => (array) $r)->all()];

        $unbalanced = DB::table('ledger_entries')->groupBy('ledger_transaction_id')->havingRaw('sum(debit) <> sum(credit)')->selectRaw('ledger_transaction_id, sum(debit)::text as debit, sum(credit)::text as credit')->limit(20)->get();
        $checks[] = ['key' => 'transactions_balanced', 'label' => 'Every ledger transaction is balanced', 'ok' => $unbalanced->isEmpty(),
            'detail' => $unbalanced->isEmpty() ? 'All transactions balance.' : $unbalanced->count().' unbalanced transaction(s).', 'rows' => $unbalanced->map(fn ($r) => (array) $r)->all()];

        $ar = DB::table('ledger_entries as e')->join('ledger_accounts as a', 'a.id', '=', 'e.ledger_account_id')->where('a.code', '1100')
            ->groupBy('e.organization_id', 'e.currency')->selectRaw('e.organization_id, e.currency, sum(e.debit - e.credit)::text as ledger')->get()->keyBy(fn ($r) => $r->organization_id.'|'.$r->currency);
        $open = DB::table('invoices')->whereNotIn('status', ['draft', 'void'])->where('kind', '!=', 'deposit')
            ->groupBy('organization_id', 'currency')->selectRaw('organization_id, currency, sum(total - amount_paid - amount_credited)::text as open')->get()->keyBy(fn ($r) => $r->organization_id.'|'.$r->currency);
        $diff = [];
        foreach (array_unique(array_merge($ar->keys()->all(), $open->keys()->all())) as $k) {
            $l = BigDecimal::of($ar[$k]->ledger ?? '0');
            $o = BigDecimal::of($open[$k]->open ?? '0');
            // Excess payments are credited to the wallet through 1100, so the receivable can only differ by refunds of paid invoices (which leave the invoice "paid").
            if ($l->compareTo($o) !== 0) {
                [$org, $cur] = explode('|', $k);
                $diff[] = ['organization_id' => $org, 'currency' => $cur, 'ledger' => (string) $l, 'open_invoices' => (string) $o, 'difference' => (string) $l->minus($o),
                    'organization' => DB::table('organizations')->where('id', $org)->value('name')];
            }
        }
        $checks[] = ['key' => 'receivables', 'label' => 'Receivables in the ledger match open invoice balances, per customer', 'ok' => $diff === [],
            'detail' => $diff === [] ? 'All customers agree.' : count($diff).' customer balance(s) differ.', 'rows' => array_slice($diff, 0, 20)];

        $wallets = DB::table('wallets as w')->leftJoinSub(DB::table('ledger_entries')->whereNotNull('wallet_id')->groupBy('wallet_id')->selectRaw('wallet_id, sum(credit - debit) as ledger'), 'l', 'l.wallet_id', '=', 'w.id')
            ->whereRaw('w.balance <> coalesce(l.ledger, 0)')->selectRaw('w.id, w.organization_id, w.currency, w.balance::text as balance, coalesce(l.ledger, 0)::text as ledger')->limit(20)->get();
        $checks[] = ['key' => 'wallets', 'label' => 'Each account balance matches its ledger entries', 'ok' => $wallets->isEmpty(),
            'detail' => $wallets->isEmpty() ? 'All account balances agree.' : $wallets->count().' account balance(s) differ.', 'rows' => $wallets->map(fn ($r) => (array) $r)->all()];

        $paymentsMissing = DB::table('payments as p')->whereIn('p.status', ['succeeded', 'partially_refunded', 'refunded'])->whereNotIn('p.verification_method', ['recorded'])
            ->whereNotExists(fn ($q) => $q->from('ledger_transactions')->whereIn('idempotency_key', [DB::raw("'payment.received:' || p.id"), DB::raw("'wallet.spend:' || p.id")]))
            ->limit(20)->get(['p.id', 'p.reference', 'p.currency', 'p.amount', 'p.verified_at']);
        $checks[] = ['key' => 'payments_posted', 'label' => 'Every verified payment is posted to the ledger', 'ok' => $paymentsMissing->isEmpty(),
            'detail' => $paymentsMissing->isEmpty() ? 'All verified payments are posted.' : $paymentsMissing->count().' payment(s) without a posting.', 'rows' => $paymentsMissing->map(fn ($r) => (array) $r)->all()];

        $invoicesMissing = DB::table('invoices as i')->whereNotIn('i.status', ['draft'])->where('i.kind', '!=', 'deposit')->where('i.total', '>', 0)
            ->whereNotExists(fn ($q) => $q->from('ledger_transactions')->where('idempotency_key', DB::raw("'invoice.issued:' || i.id")))->limit(20)->get(['i.id', 'i.number', 'i.currency', 'i.total']);
        $checks[] = ['key' => 'invoices_posted', 'label' => 'Every issued invoice is posted to the ledger', 'ok' => $invoicesMissing->isEmpty(),
            'detail' => $invoicesMissing->isEmpty() ? 'All issued invoices are posted.' : $invoicesMissing->count().' invoice(s) without a posting.', 'rows' => $invoicesMissing->map(fn ($r) => (array) $r)->all()];

        $voidedNotReversed = DB::table('invoices as i')->where('i.status', 'void')->whereExists(fn ($q) => $q->from('ledger_transactions')->where('idempotency_key', DB::raw("'invoice.issued:' || i.id")))
            ->whereNotExists(fn ($q) => $q->from('ledger_transactions as r')->join('ledger_transactions as o', 'o.id', '=', 'r.reverses_transaction_id')->where('o.idempotency_key', DB::raw("'invoice.issued:' || i.id")))
            ->whereNotExists(fn ($q) => $q->from('ledger_transactions')->where('idempotency_key', DB::raw("'invoice.voided:' || i.id"))) // voids posted before reversals were linked
            ->limit(20)->get(['i.id', 'i.number']);
        $checks[] = ['key' => 'voids_reversed', 'label' => 'Every voided invoice has a reversing entry', 'ok' => $voidedNotReversed->isEmpty(),
            'detail' => $voidedNotReversed->isEmpty() ? 'All voids are reversed.' : $voidedNotReversed->count().' void(s) without a reversal.', 'rows' => $voidedNotReversed->map(fn ($r) => (array) $r)->all()];

        return ['generated_at' => now()->toIso8601String(), 'ok' => collect($checks)->every(fn ($c) => $c['ok']), 'checks' => $checks];
    }

    /**
     * Import a settlement statement (CSV with columns transaction_id, amount, currency[, date]) for a
     * gateway and a date range, and match it against verified payments.
     */
    public function statement(PaymentGateway $gateway, string $csv, CarbonImmutable $from, CarbonImmutable $to, StaffUser $staff): ReconciliationRun
    {
        $rows = array_values(array_filter(array_map('str_getcsv', preg_split('/\R/', trim($csv)) ?: []), fn ($r) => count($r) >= 3));
        if ($rows && ! is_numeric(str_replace(',', '', (string) $rows[0][1]))) {
            array_shift($rows); // header
        }
        if ($rows === [] || count($rows) > 20000) {
            throw ApiException::make('reconciliation.statement', 'The statement needs between 1 and 20,000 rows of: transaction id, amount, currency.', 422);
        }

        return DB::transaction(function () use ($gateway, $rows, $from, $to, $staff) {
            $run = ReconciliationRun::query()->create(['payment_gateway_id' => $gateway->id, 'statement_date' => $to->toDateString(), 'status' => 'running',
                'matched_count' => 0, 'unmatched_count' => 0, 'started_by' => $staff->id]);
            $payments = DB::table('payments')->where('payment_gateway_id', $gateway->id)->whereIn('status', ['succeeded', 'partially_refunded', 'refunded'])
                ->whereBetween('verified_at', [$from->startOfDay(), $to->endOfDay()])->get(['id', 'gateway_txn_id', 'reference', 'currency', 'amount']);
            $byTxn = $payments->keyBy(fn ($p) => (string) ($p->gateway_txn_id ?: $p->reference));
            $seen = [];
            $matched = 0;
            $unmatched = 0;
            foreach ($rows as $r) {
                $txn = trim((string) $r[0]);
                $amount = BigDecimal::of(str_replace(',', '', trim((string) $r[1])));
                $cur = strtoupper(trim((string) $r[2]));
                $local = $byTxn[$txn] ?? DB::table('payments')->where('payment_gateway_id', $gateway->id)->where(fn ($q) => $q->where('gateway_txn_id', $txn)->orWhere('reference', $txn))->first(['id', 'gateway_txn_id', 'reference', 'currency', 'amount']);
                $result = ! $local ? 'missing_local' : (($local->currency === $cur && BigDecimal::of((string) $local->amount)->compareTo($amount) === 0) ? 'matched' : 'amount_mismatch');
                if ($local) {
                    $seen[$local->id] = true;
                }
                $result === 'matched' ? $matched++ : $unmatched++;
                $this->item($run->id, $local?->id, $txn, $cur, (string) $amount->abs(), $result);
            }
            foreach ($payments as $p) {
                if (! isset($seen[$p->id])) {
                    $unmatched++;
                    $this->item($run->id, $p->id, (string) ($p->gateway_txn_id ?: $p->reference), $p->currency, (string) $p->amount, 'missing_gateway');
                }
            }
            $run->forceFill(['status' => 'completed', 'matched_count' => $matched, 'unmatched_count' => $unmatched])->save();

            return $run;
        });
    }

    private function item(string $runId, ?string $paymentId, string $txn, string $currency, string $amount, string $result): void
    {
        DB::table('reconciliation_items')->insert(['id' => strtolower((string) Str::ulid()), 'reconciliation_run_id' => $runId, 'payment_id' => $paymentId,
            'gateway_txn_id' => mb_substr($txn !== '' ? $txn : '(blank)', 0, 190), // An unknown currency code (typo in the statement) is stored as the default currency; the row is a mismatch anyway.
            'currency' => DB::table('currencies')->where('code', $currency)->exists() ? $currency : (string) config('nelsis.money.default_currency'),
            'amount' => $amount, 'result' => $result, 'created_at' => now(), 'updated_at' => now()]);
    }
}
