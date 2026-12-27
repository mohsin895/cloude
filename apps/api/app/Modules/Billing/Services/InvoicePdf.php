<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Core\Pdf\PdfDocument;
use App\Core\Support\Money\MoneyMath;
use App\Modules\Billing\Models\BillingEntity;
use App\Modules\Billing\Models\CreditNote;
use App\Modules\Billing\Models\Invoice;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Renders an issued invoice (or credit note) to PDF from its stored, immutable data. Dates are shown
 * in the billing timezone. The document is rendered on request, so it always shows the current
 * payment status alongside the unchanged amounts.
 */
final class InvoicePdf
{
    private const INK = [0.11, 0.1, 0.14];

    private const MUTED = [0.42, 0.41, 0.48];

    private const BRAND = [0.412, 0.153, 0.933]; // #6927EE logo violet

    public static function render(Invoice $inv): string
    {
        $entity = BillingEntity::query()->findOrFail($inv->billing_entity_id);
        $tz = InvoiceNumberAllocator::timezone();
        $cur = $inv->currency;
        $m = fn (Money $x) => $cur.' '.number_format((float) (string) $x->getAmount(), MoneyMath::minorDigits($cur));
        $d = fn ($t) => $t ? $t->setTimezone($tz)->format('j M Y') : '-';
        $taxed = $inv->tax_total->isPositive();

        $pdf = (new PdfDocument(($taxed ? 'Tax invoice ' : 'Invoice ').$inv->number))->addPage();
        $pdf->rect(0, 0, PdfDocument::WIDTH, 6, self::BRAND);
        $pdf->text(48, 54, $entity->legal_name ?: $entity->name, 15, true, self::INK);
        $y = 70;
        foreach (array_filter([$entity->address['line1'] ?? null, $entity->address['line2'] ?? null, trim(($entity->address['city'] ?? '').' '.($entity->address['postal_code'] ?? '')), $entity->address['country'] ?? null,
            $entity->tax_number ? 'Tax registration: '.$entity->tax_number : null]) as $l) {
            $pdf->text(48, $y, (string) $l, 8.5, false, self::MUTED);
            $y += 12;
        }
        $pdf->text(547, 54, $inv->status === 'draft' ? 'DRAFT INVOICE' : ($taxed ? 'TAX INVOICE' : 'INVOICE'), 18, true, self::BRAND, 'right');
        $pdf->text(547, 72, (string) ($inv->number ?? 'Not issued'), 10, true, self::INK, 'right');

        $meta = [['Issued', $d($inv->issued_at)], ['Due', $d($inv->due_at)], ['Status', strtoupper(str_replace('_', ' ', $inv->status))]];
        if ($inv->period_start && $inv->period_end) {
            $meta[] = ['Period', $d($inv->period_start).' - '.$d($inv->period_end)];
        }
        $my = 92;
        foreach ($meta as [$k, $v]) {
            $pdf->text(440, $my, $k, 8.5, false, self::MUTED, 'right');
            $pdf->text(547, $my, $v, 8.5, true, self::INK, 'right');
            $my += 12;
        }

        $y = max($y, $my) + 18;
        $pdf->text(48, $y, 'BILL TO', 8, true, self::MUTED);
        $y += 14;
        $a = (array) $inv->billing_address;
        $c = (array) $inv->customer;
        foreach (array_filter([$a['name'] ?? $c['organization'] ?? null, $a['line1'] ?? null, $a['line2'] ?? null, trim(($a['city'] ?? '').' '.($a['postal_code'] ?? '')), $a['country'] ?? null,
            ($a['tax_id'] ?? $c['tax_id'] ?? null) ? 'Tax ID: '.($a['tax_id'] ?? $c['tax_id']) : null, $c['email'] ?? null]) as $i => $l) {
            $pdf->text(48, $y, (string) $l, 9, $i === 0, $i === 0 ? self::INK : self::MUTED);
            $y += 12;
        }

        // Lines
        $y += 14;
        $cols = [48 => 'Description', 330 => 'Qty', 400 => 'Unit price', 470 => 'Tax', 547 => 'Amount'];
        $pdf->rect(40, $y - 11, 515, 18, [0.96, 0.95, 0.97]);
        foreach ($cols as $x => $label) {
            $pdf->text((float) $x, $y + 1, $label, 8, true, self::MUTED, $x === 48 ? 'left' : 'right');
        }
        $y += 20;
        foreach ($inv->lines()->orderBy('created_at')->orderBy('id')->get() as $l) {
            if ($y > 720) {
                $pdf->addPage();
                $y = 60;
            }
            $desc = $l->description;
            $yy = $pdf->paragraph(48, $y, 250, $desc, 9, 11, false, self::INK);
            if ($l->period_start && $l->period_end) {
                $pdf->text(48, $yy, $d($l->period_start).' - '.$d($l->period_end), 7.5, false, self::MUTED);
                $yy += 10;
            }
            $qty = rtrim(rtrim((string) $l->quantity, '0'), '.');
            $pdf->text(330, $y, $qty, 9, false, self::INK, 'right');
            $pdf->text(400, $y, $m($l->unit_amount), 9, false, self::INK, 'right');
            $pdf->text(470, $y, $l->tax_amount->isPositive() ? rtrim(rtrim((string) $l->tax_rate_percent, '0'), '.').'%'.($l->tax_inclusive ? ' incl.' : '') : '-', 8.5, false, self::MUTED, 'right');
            $pdf->text(547, $y, $m($l->total->minus($l->tax_inclusive ? MoneyMath::zero($cur) : $l->tax_amount)), 9, false, self::INK, 'right');
            $y = max($yy, $y + 12) + 6;
            $pdf->line(48, $y - 6, 547, $y - 6);
        }

        // Totals and tax breakdown
        $y += 8;
        if ($y > 660) {
            $pdf->addPage();
            $y = 60;
        }
        $ty = $y;
        foreach (InvoiceService::taxBreakdown($inv) as $t) {
            $pdf->text(48, $ty, "{$t['name']} {$t['rate_percent']}%".($t['inclusive'] ? ' (included)' : '').' on '.$m(MoneyMath::fromMinor($t['taxable_minor'], $cur)).': '.$m(MoneyMath::fromMinor($t['tax_minor'], $cur)), 8.5, false, self::MUTED);
            $ty += 12;
        }
        $rows = [['Subtotal', $inv->subtotal], ['Tax', $inv->tax_total], ['Total', $inv->total]];
        if ($inv->amount_paid->isPositive()) {
            $rows[] = ['Paid', $inv->amount_paid];
        }
        if ($inv->amount_credited->isPositive()) {
            $rows[] = ['Credited', $inv->amount_credited];
        }
        $rows[] = ['Balance due', $inv->status === 'void' ? MoneyMath::zero($cur) : $inv->total->minus($inv->amount_paid)->minus($inv->amount_credited)];
        foreach ($rows as [$k, $v]) {
            $strong = in_array($k, ['Total', 'Balance due'], true);
            $pdf->text(440, $y, $k, $strong ? 10 : 9, $strong, $strong ? self::INK : self::MUTED, 'right');
            $pdf->text(547, $y, $m($v), $strong ? 10 : 9, $strong, self::INK, 'right');
            $y += $strong ? 16 : 13;
        }

        $y = max($y, $ty) + 16;
        $payments = DB::table('payment_allocations as a')->join('payments as p', 'p.id', '=', 'a.payment_id')->where('a.invoice_id', $inv->id)->where('p.status', '!=', 'failed')
            ->orderBy('p.verified_at')->get(['p.reference', 'p.method', 'p.verified_at', 'a.amount']);
        if ($payments->isNotEmpty()) {
            $pdf->text(48, $y, 'PAYMENTS', 8, true, self::MUTED);
            $y += 13;
            foreach ($payments as $p) {
                $pdf->text(48, $y, sprintf('%s  %s  %s  %s', $p->verified_at ? CarbonImmutable::parse($p->verified_at)->setTimezone($tz)->format('j M Y') : '-', str_replace('_', ' ', (string) $p->method), $p->reference ?? '', $m(MoneyMath::of((string) $p->amount, $cur))), 8.5, false, self::MUTED);
                $y += 12;
            }
            $y += 6;
        }
        foreach (CreditNote::query()->where('invoice_id', $inv->id)->orderBy('issued_at')->get() as $cn) {
            $pdf->text(48, $y, "Credit note {$cn->number} ({$d($cn->issued_at)}): {$m($cn->total)} - {$cn->reason}", 8.5, false, self::MUTED);
            $y += 12;
        }
        if ($inv->notes) {
            $y = $pdf->paragraph(48, $y + 8, 500, $inv->notes, 8.5, 11);
        }
        if ($inv->fx_rate && $inv->reporting_currency && $inv->reporting_currency !== $cur) {
            $pdf->text(48, $y + 6, "For reference: 1 {$cur} = ".rtrim(rtrim((string) $inv->fx_rate, '0'), '.')." {$inv->reporting_currency} on the issue date.", 7.5, false, self::MUTED);
        }
        $pdf->line(48, 800, 547, 800);
        $pdf->text(48, 814, ($entity->legal_name ?: $entity->name).' - '.$inv->number, 7.5, false, self::MUTED);
        $pdf->text(547, 814, 'Questions about this invoice? Reply to the email it came with.', 7.5, false, self::MUTED, 'right');

        return $pdf->output();
    }

    public static function renderCreditNote(CreditNote $cn): string
    {
        $inv = Invoice::query()->findOrFail($cn->invoice_id);
        $entity = BillingEntity::query()->findOrFail($inv->billing_entity_id);
        $tz = InvoiceNumberAllocator::timezone();
        $cur = $cn->currency;
        $m = fn (Money $x) => $cur.' '.number_format((float) (string) $x->getAmount(), MoneyMath::minorDigits($cur));
        $pdf = (new PdfDocument('Credit note '.$cn->number))->addPage();
        $pdf->rect(0, 0, PdfDocument::WIDTH, 6, self::BRAND);
        $pdf->text(48, 54, $entity->legal_name ?: $entity->name, 15, true, self::INK);
        $pdf->text(547, 54, 'CREDIT NOTE', 18, true, self::BRAND, 'right');
        $pdf->text(547, 72, $cn->number, 10, true, self::INK, 'right');
        $pdf->text(547, 88, 'Issued '.$cn->issued_at->setTimezone($tz)->format('j M Y'), 8.5, false, self::MUTED, 'right');
        $pdf->text(48, 120, 'For invoice '.$inv->number.' - '.(((array) $inv->customer)['organization'] ?? ''), 10, true, self::INK);
        $y = $pdf->paragraph(48, 140, 500, 'Reason: '.$cn->reason, 9, 12);
        $pdf->text(48, $y + 6, 'Applied to: '.match ($cn->applied_to) {
            'wallet' => 'account balance', 'refund' => 'refund to the original payment method', default => 'the invoice balance'
        }, 9, false, self::MUTED);
        $y += 34;
        foreach ([['Credit (before tax)', $cn->subtotal], ['Tax', $cn->tax_total], ['Total credit', $cn->total]] as [$k, $v]) {
            $pdf->text(440, $y, $k, 10, $k === 'Total credit', self::INK, 'right');
            $pdf->text(547, $y, $m($v), 10, $k === 'Total credit', self::INK, 'right');
            $y += 16;
        }

        return $pdf->output();
    }
}
