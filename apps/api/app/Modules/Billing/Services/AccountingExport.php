<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Portal\Services\ListQuery;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CSV exports for accountants and accounting software. Dates are in the billing timezone; amounts are
 * plain decimals in their own currency, with debits and credits in separate columns (never negative
 * numbers), so the files import cleanly into general-ledger tools.
 *
 *  journal        every ledger entry (one row per line, grouped by transaction)
 *  trial_balance  account balances at the end of the period
 *  invoices       invoice register with tax and settlement
 *  credit_notes   credit note register
 *  payments       verified payments with method and provider reference
 *  tax            tax charged per rate and month, net of credit notes and refunds (from the ledger)
 */
final class AccountingExport
{
    public const REPORTS = ['journal', 'trial_balance', 'invoices', 'credit_notes', 'payments', 'tax'];

    public function stream(string $report, CarbonImmutable $from, CarbonImmutable $to): StreamedResponse
    {
        $tz = InvoiceNumberAllocator::timezone();
        $start = $from->setTimezone($tz)->startOfDay()->utc();
        $end = $to->setTimezone($tz)->endOfDay()->utc();
        $d = fn (?string $ts, string $fmt = 'Y-m-d') => $ts ? CarbonImmutable::parse($ts)->setTimezone($tz)->format($fmt) : '';
        $name = "{$report}-{$from->format('Ymd')}-{$to->format('Ymd')}";

        return match ($report) {
            'journal' => ListQuery::csv($name, ['Date', 'Transaction', 'Type', 'Account code', 'Account name', 'Debit', 'Credit', 'Currency', 'Description', 'Organization', 'Reference type', 'Reference id', 'Reverses'],
                (function () use ($start, $end, $d) {
                    $q = DB::table('ledger_entries as e')->join('ledger_transactions as t', 't.id', '=', 'e.ledger_transaction_id')->join('ledger_accounts as a', 'a.id', '=', 'e.ledger_account_id')
                        ->leftJoin('organizations as o', 'o.id', '=', 't.organization_id')->whereBetween('t.occurred_at', [$start, $end])
                        ->orderBy('t.occurred_at')->orderBy('t.id')->orderBy('e.id')
                        ->select('t.occurred_at', 't.id as tx', 't.type', 'a.code', 'a.name', 'e.debit', 'e.credit', 'e.currency', 't.description', 'o.name as org', 't.reference_type', 't.reference_id', 't.reverses_transaction_id');
                    foreach ($q->cursor() as $r) {
                        yield [$d($r->occurred_at, 'Y-m-d H:i:s'), $r->tx, $r->type, $r->code, $r->name, ListQuery::decimal($r->debit, $r->currency), ListQuery::decimal($r->credit, $r->currency),
                            $r->currency, $r->description, $r->org, $r->reference_type, $r->reference_id, $r->reverses_transaction_id];
                    }
                })()),
            'trial_balance' => ListQuery::csv($name, ['Account code', 'Account name', 'Type', 'Currency', 'Debits', 'Credits', 'Balance side', 'Balance'], (function () use ($end) {
                $rows = DB::table('ledger_entries as e')->join('ledger_transactions as t', 't.id', '=', 'e.ledger_transaction_id')->join('ledger_accounts as a', 'a.id', '=', 'e.ledger_account_id')
                    ->where('t.occurred_at', '<=', $end)->groupBy('a.code', 'a.name', 'a.type', 'e.currency')->orderBy('a.code')
                    ->selectRaw('a.code, a.name, a.type, e.currency, sum(e.debit)::text as debit, sum(e.credit)::text as credit')->get();
                foreach ($rows as $r) {
                    $diff = BigDecimal::of($r->debit)->minus($r->credit);
                    yield [$r->code, $r->name, $r->type, $r->currency, ListQuery::decimal($r->debit, $r->currency), ListQuery::decimal($r->credit, $r->currency),
                        $diff->isNegative() ? 'credit' : 'debit', ListQuery::decimal((string) $diff->abs(), $r->currency)];
                }
            })()),
            'invoices' => ListQuery::csv($name, ['Number', 'Kind', 'Status', 'Issued', 'Due', 'Customer', 'Tax ID', 'Country', 'Currency', 'Subtotal', 'Tax', 'Total', 'Paid', 'Credited', 'Balance', 'Paid on', 'FX rate', 'Reporting currency'],
                (function () use ($start, $end, $d) {
                    $q = DB::table('invoices')->whereNotIn('status', ['draft'])->whereBetween('issued_at', [$start, $end])->orderBy('issued_at')->orderBy('number');
                    foreach ($q->cursor() as $i) {
                        $c = json_decode((string) $i->customer, true) ?: [];
                        $a = json_decode((string) $i->billing_address, true) ?: [];
                        $balance = BigDecimal::of((string) $i->total)->minus((string) $i->amount_paid)->minus((string) $i->amount_credited);
                        yield [$i->number, $i->kind, $i->status, $d($i->issued_at), $d($i->due_at), $c['organization'] ?? ($a['name'] ?? ''), $c['tax_id'] ?? ($a['tax_id'] ?? ''), $a['country'] ?? '',
                            $i->currency, ListQuery::decimal($i->subtotal, $i->currency), ListQuery::decimal($i->tax_total, $i->currency), ListQuery::decimal($i->total, $i->currency),
                            ListQuery::decimal($i->amount_paid, $i->currency), ListQuery::decimal($i->amount_credited, $i->currency),
                            $i->status === 'void' ? '0' : ListQuery::decimal((string) $balance, $i->currency), $d($i->paid_at), $i->fx_rate, $i->reporting_currency];
                    }
                })()),
            'credit_notes' => ListQuery::csv($name, ['Number', 'Issued', 'Invoice', 'Kind', 'Applied to', 'Currency', 'Subtotal', 'Tax', 'Total', 'Reason'], (function () use ($start, $end, $d) {
                $q = DB::table('credit_notes as c')->join('invoices as i', 'i.id', '=', 'c.invoice_id')->whereBetween('c.issued_at', [$start, $end])->orderBy('c.issued_at')
                    ->select('c.*', 'i.number as invoice_number');
                foreach ($q->cursor() as $c) {
                    yield [$c->number, $d($c->issued_at), $c->invoice_number, $c->kind, $c->applied_to, $c->currency, ListQuery::decimal($c->subtotal, $c->currency),
                        ListQuery::decimal($c->tax_total, $c->currency), ListQuery::decimal($c->total, $c->currency), $c->reason];
                }
            })()),
            'payments' => ListQuery::csv($name, ['Verified', 'Reference', 'Provider reference', 'Method', 'Gateway', 'Verification', 'Status', 'Currency', 'Amount', 'Fee', 'Customer', 'Invoices'],
                (function () use ($start, $end, $d) {
                    $q = DB::table('payments as p')->join('payment_gateways as g', 'g.id', '=', 'p.payment_gateway_id')->leftJoin('organizations as o', 'o.id', '=', 'p.organization_id')
                        ->whereIn('p.status', ['succeeded', 'partially_refunded', 'refunded'])->whereBetween('p.verified_at', [$start, $end])->orderBy('p.verified_at')
                        ->select('p.*', 'g.name as gateway', 'o.name as org');
                    foreach ($q->cursor() as $p) {
                        yield [$d($p->verified_at, 'Y-m-d H:i:s'), $p->reference, $p->gateway_txn_id, $p->method, $p->gateway, $p->verification_method, $p->status, $p->currency,
                            ListQuery::decimal($p->amount, $p->currency), ListQuery::decimal($p->fee, $p->currency), $p->org,
                            DB::table('payment_allocations as a')->join('invoices as i', 'i.id', '=', 'a.invoice_id')->where('a.payment_id', $p->id)->pluck('i.number')->implode(' ')];
                    }
                })()),
            'tax' => ListQuery::csv($name, ['Month', 'Currency', 'Tax charged on invoices', 'Tax reversed (credit notes, refunds, voids)', 'Net tax payable'], (function () use ($start, $end, $tz) {
                $key = "to_char(t.occurred_at AT TIME ZONE '{$tz}', 'YYYY-MM')";
                $rows = DB::table('ledger_entries as e')->join('ledger_transactions as t', 't.id', '=', 'e.ledger_transaction_id')->join('ledger_accounts as a', 'a.id', '=', 'e.ledger_account_id')
                    ->where('a.code', '2200')->whereBetween('t.occurred_at', [$start, $end])->groupByRaw("{$key}, e.currency")->orderByRaw($key)
                    ->selectRaw("{$key} as month, e.currency, sum(e.credit)::text as charged, sum(e.debit)::text as reversed")->get();
                foreach ($rows as $r) {
                    $net = BigDecimal::of($r->charged)->minus($r->reversed);
                    yield [$r->month, $r->currency, ListQuery::decimal($r->charged, $r->currency), ListQuery::decimal($r->reversed, $r->currency), ($net->isNegative() ? '(' : '').ListQuery::decimal((string) $net->abs(), $r->currency).($net->isNegative() ? ')' : '')];
                }
            })()),
            default => throw new \InvalidArgumentException("Unknown accounting report: {$report}"),
        };
    }
}
