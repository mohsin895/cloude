<?php

declare(strict_types=1);

namespace App\Modules\Management\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Support\Money\MoneyMath;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Services\InvoiceService;
use App\Modules\Companies\Models\Organization;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Models\User;
use App\Modules\Management\Models\Quotation;
use App\Modules\Management\Notifications\QuotationSent;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Custom quotations: staff price a bespoke deal line by line, optionally with discounts; a quotation above the approval
 * threshold waits for a second person before it can be sent; the customer accepts or declines in their account; an accepted
 * quotation becomes a normal invoice through the invoice engine (so tax, numbering and ledger postings are the usual ones).
 * Prices here are what staff typed: nothing is looked up or guessed.
 */
final class QuotationService
{
    public function __construct(private readonly AuditLogger $audit, private readonly InvoiceService $invoices) {}

    /**
     * @param  list<array{description:string, quantity:numeric-string|int|float, unit_amount:string, discount_percent?:numeric-string|int|float|null, plan_id?:?string}>  $lines
     * @param  array{title:string, currency:string, valid_until?:?string, terms?:?string, internal_notes?:?string, quote_request_id?:?string}  $data
     */
    public function create(Organization $org, array $data, array $lines, StaffUser $staff): Quotation
    {
        return DB::transaction(function () use ($org, $data, $lines, $staff) {
            $q = Quotation::query()->create(['number' => $this->number(), 'organization_id' => $org->id, 'status' => 'draft', 'currency' => strtoupper($data['currency']), 'created_by' => $staff->id,
                'title' => $data['title'], 'valid_until' => $data['valid_until'] ?? null, 'terms' => $data['terms'] ?? null, 'internal_notes' => $data['internal_notes'] ?? null,
                'quote_request_id' => $data['quote_request_id'] ?? null, 'subtotal' => '0', 'discount_total' => '0', 'total' => '0']);
            $this->setLines($q, $lines);

            return $q->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>|null  $lines
     */
    public function update(Quotation $q, array $data, ?array $lines): Quotation
    {
        if ($q->status !== 'draft') {
            throw ApiException::make('quotation.state', 'Only a draft can be edited. Withdraw it first.', 409);
        }

        return DB::transaction(function () use ($q, $data, $lines) {
            $q->fill(array_intersect_key($data, array_flip(['title', 'valid_until', 'terms', 'internal_notes'])))->save();
            if ($lines !== null) {
                $this->setLines($q, $lines);
            }

            return $q->refresh();
        });
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function setLines(Quotation $q, array $lines): void
    {
        if ($lines === []) {
            throw ApiException::make('quotation.empty', 'A quotation needs at least one line.', 422);
        }
        $cur = $q->currency;
        $digits = MoneyMath::minorDigits($cur);
        $q->lines()->delete();
        $sub = BigDecimal::zero();
        $total = BigDecimal::zero();
        foreach (array_values($lines) as $i => $l) {
            $qty = BigDecimal::of((string) $l['quantity']);
            $unit = BigDecimal::of((string) $l['unit_amount']);
            $disc = BigDecimal::of((string) ($l['discount_percent'] ?? 0));
            if ($qty->isNegativeOrZero() || $unit->isNegative() || $disc->isNegative() || $disc->isGreaterThan(100)) {
                throw ApiException::make('quotation.line', 'Quantity must be positive, the price cannot be negative and a discount is 0 to 100 percent.', 422);
            }
            $gross = $qty->multipliedBy($unit)->toScale($digits, RoundingMode::HalfUp);
            $net = $gross->multipliedBy(BigDecimal::of(100)->minus($disc))->dividedBy(100, $digits, RoundingMode::HalfUp);
            $q->lines()->create(['sort' => $i, 'currency' => $q->currency, 'description' => mb_substr((string) $l['description'], 0, 300), 'plan_id' => $l['plan_id'] ?? null, 'quantity' => (string) $qty,
                'unit_amount' => (string) $unit, 'discount_percent' => (string) $disc, 'line_total' => (string) $net]);
            $sub = $sub->plus($gross);
            $total = $total->plus($net);
        }
        $q->forceFill(['subtotal' => (string) $sub, 'total' => (string) $total, 'discount_total' => (string) $sub->minus($total)])->save();
    }

    public function totalMinor(Quotation $q): int
    {
        return MoneyMath::toMinor(MoneyMath::of((string) $q->total, $q->currency));
    }

    /**
     * Send a draft to the customer, or, when the approval policy requires it for this amount, park it until a second person approves.
     *
     * @return array{status: string, approval_id?: string}
     */
    public function submit(Quotation $q, StaffUser $staff, ApprovalWorkflow $workflow): array
    {
        if ($q->status !== 'draft') {
            throw ApiException::make('quotation.state', 'Only a draft can be submitted.', 409);
        }
        if ($q->lines()->count() === 0 || $q->valid_until === null || $q->valid_until->isPast()) {
            throw ApiException::make('quotation.incomplete', 'Add at least one line and a validity date in the future before sending.', 422);
        }
        if (! $workflow->requires('quotation.send', $this->totalMinor($q), $q->currency)) {
            $this->deliver($q, $staff);

            return ['status' => 'sent'];
        }

        return DB::transaction(function () use ($q, $staff, $workflow) {
            $req = $workflow->request('quotation.send', ['quotation_id' => $q->id], 'Send quotation '.$q->number.' ('.$q->currency.' '.$q->total.')', $staff, $q->organization_id, $this->totalMinor($q), $q->currency, 'quotations', $q->id);
            $q->forceFill(['status' => 'pending_approval', 'approval_request_id' => $req->id])->save();

            return ['status' => 'pending_approval', 'approval_id' => $req->id];
        });
    }

    /** Sends a draft, or one whose approval was just granted. */
    public function deliver(Quotation $q, StaffUser $staff, bool $viaApproval = false): array
    {
        $q = Quotation::query()->whereKey($q->id)->lockForUpdate()->firstOrFail();
        if (! in_array($q->status, $viaApproval ? ['pending_approval'] : ['draft', 'approved'], true)) {
            throw ApiException::make('quotation.state', 'This quotation cannot be sent in its current state.', 409);
        }
        if ($q->valid_until === null || $q->valid_until->isPast()) {
            throw ApiException::make('quotation.validity', 'Set a validity date in the future before sending.', 422);
        }
        $q->forceFill(['status' => 'sent', 'sent_at' => now()])->save();
        $this->audit->record('quotation.sent', $q, null, ['total' => $q->total], ['via_approval' => $viaApproval], $staff);
        $owner = DB::table('users')->where('id', Organization::query()->whereKey($q->organization_id)->value('owner_id'))->first();
        if ($owner) {
            DB::afterCommit(fn () => User::query()->find($owner->id)?->notify(new QuotationSent($q)));
        }

        return ['quotation' => $q->number, 'sent_at' => $q->sent_at?->toIso8601String()];
    }

    public function respond(Quotation $q, bool $accept): Quotation
    {
        return DB::transaction(function () use ($q, $accept) {
            $q = Quotation::query()->whereKey($q->id)->lockForUpdate()->firstOrFail();
            if ($q->status !== 'sent') {
                throw ApiException::make('quotation.state', 'This quotation is not open for a reply.', 409);
            }
            if ($q->valid_until && $q->valid_until->endOfDay()->isPast()) {
                $q->forceFill(['status' => 'expired'])->save();
                throw ApiException::make('quotation.expired', 'This quotation has expired. Ask us for a new one.', 410);
            }
            $q->forceFill(['status' => $accept ? 'accepted' : 'declined', 'responded_at' => now()])->save();
            $this->audit->record($accept ? 'quotation.accepted' : 'quotation.declined', $q, null, null, ['by' => 'customer']);

            return $q;
        });
    }

    /** An accepted quotation becomes an invoice: the invoice engine adds tax and numbers it exactly like any other. */
    public function invoice(Quotation $q, StaffUser $staff): Invoice
    {
        return DB::transaction(function () use ($q, $staff) {
            $q = Quotation::query()->whereKey($q->id)->lockForUpdate()->firstOrFail();
            if ($q->status !== 'accepted') {
                throw ApiException::make('quotation.state', 'Only an accepted quotation can be invoiced.', 409);
            }
            $org = Organization::query()->findOrFail($q->organization_id);
            $inv = $this->invoices->draft($org, $q->currency, ['kind' => 'one_time', 'idempotency_key' => 'quotation:'.$q->id, 'notes' => 'Quotation '.$q->number, 'created_by' => $staff->id]);
            foreach ($q->lines()->orderBy('sort')->get() as $l) {
                // The line total already includes the discount; the invoice line carries the net unit price so the invoice adds up to the quotation.
                $net = BigDecimal::of((string) $l->line_total)->dividedBy((string) $l->quantity, MoneyMath::minorDigits($q->currency) + 4, RoundingMode::HalfUp);
                $this->invoices->addLine($inv, ['description' => $l->description, 'quantity' => (string) $l->quantity, 'unit_amount' => MoneyMath::of((string) $net, $q->currency), 'kind' => 'service']);
            }
            $issued = $this->invoices->issue($inv);
            $q->forceFill(['status' => 'invoiced', 'invoice_id' => $issued->id])->save();
            $this->audit->record('quotation.invoiced', $q, null, ['invoice' => $issued->number], [], $staff);

            return $issued;
        });
    }

    private function number(): string
    {
        do {
            $n = 'QT-'.now()->format('ymd').'-'.Str::upper(Str::random(5));
        } while (Quotation::query()->where('number', $n)->exists());

        return $n;
    }
}
