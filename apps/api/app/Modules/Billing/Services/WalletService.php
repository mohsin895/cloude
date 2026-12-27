<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Core\Exceptions\ApiException;
use App\Core\Support\Money\MoneyMath;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\LedgerTransaction;
use App\Modules\Companies\Models\Organization;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Payments\Models\Payment;
use App\Modules\Wallets\Models\Wallet;
use Illuminate\Support\Facades\DB;

/**
 * Account balance (one wallet per organisation and currency). Every change is a ledger transaction on
 * account 2000 with the wallet id, and the wallet's balance column moves in the same database
 * transaction, so the two always agree (reconciliation checks it).
 *
 *  deposit       the customer adds funds: a tax-free deposit invoice, paid by card, mobile banking or
 *                bank transfer; the balance rises only when that payment is verified.
 *  grantCredit   staff give credit (goodwill, compensation) — a cost on 4900, with a reason.
 *  reverseCredit the correction for a credit given in error: a reversing entry, never an edit.
 */
final class WalletService
{
    /** Smallest and largest single deposit, in minor units, per currency. */
    public const DEPOSIT_LIMITS = ['BDT' => [50000, 50000000], 'USD' => [500, 500000]];

    public function __construct(private readonly InvoiceService $invoices, private readonly LedgerPoster $ledger) {}

    public function depositInvoice(Organization $org, string $currency, int $amountMinor, string $idempotencyKey): Invoice
    {
        $cur = strtoupper($currency);
        [$min, $max] = self::DEPOSIT_LIMITS[$cur] ?? [100, 100000000];
        if ($amountMinor < $min || $amountMinor > $max) {
            $fmt = fn (int $x) => $cur.' '.number_format($x / 10 ** MoneyMath::minorDigits($cur), MoneyMath::minorDigits($cur));
            throw ApiException::make('wallet.deposit_amount', "Add between {$fmt($min)} and {$fmt($max)} at a time.", 422);
        }
        if (Wallet::query()->where(['organization_id' => $org->id, 'currency' => $cur, 'status' => 'frozen'])->exists()) {
            throw ApiException::make('wallet.frozen', 'This account balance is frozen. Contact billing support.', 409);
        }

        return DB::transaction(function () use ($org, $cur, $amountMinor, $idempotencyKey) {
            $inv = $this->invoices->draft($org, $cur, ['kind' => 'deposit', 'idempotency_key' => 'deposit:'.$org->id.':'.$idempotencyKey]);
            if ($inv->status === 'draft' && $inv->lines()->doesntExist()) {
                $this->invoices->addLine($inv, ['kind' => 'deposit', 'description' => 'Add funds to account balance ('.$cur.')', 'unit_amount' => MoneyMath::fromMinor($amountMinor, $cur), 'no_tax' => true]);
            }

            return $this->invoices->issue($inv, now()->addDays(3), deliver: false);
        });
    }

    /** Called inside the payment's transaction when a deposit invoice is fully paid. */
    public function creditDeposit(Invoice $invoice, Payment $payment): void
    {
        // Money already received is always credited, even to a frozen balance (staff then decide).
        $wallet = $this->wallet($invoice->organization_id, $invoice->currency, allowFrozen: true);
        $tx = $this->ledger->post('wallet.deposit', $invoice->currency, [
            ['account' => '1100', 'debit' => $invoice->total],
            ['account' => '2000', 'credit' => $invoice->total, 'wallet_id' => $wallet->id],
        ], 'wallet.deposit:'.$invoice->id, "Funds added ({$invoice->number})", $invoice, $invoice->organization_id);
        if ($tx->wasRecentlyCreated) {
            $wallet->forceFill(['balance' => MoneyMath::toDecimalString($wallet->balance->plus($invoice->total))])->save();
        }
    }

    public function grantCredit(Organization $org, string $currency, int $amountMinor, string $reason, StaffUser $staff, string $idempotencyKey): LedgerTransaction
    {
        $amount = MoneyMath::fromMinor($amountMinor, strtoupper($currency));
        if (! $amount->isPositive()) {
            throw ApiException::make('wallet.amount', 'Enter an amount above zero.', 422);
        }

        return DB::transaction(function () use ($org, $amount, $reason, $staff, $idempotencyKey) {
            $wallet = $this->wallet($org->id, $amount->getCurrency()->getCurrencyCode());
            $tx = $this->ledger->post('wallet.credit_granted', $amount->getCurrency()->getCurrencyCode(), [
                ['account' => '4900', 'debit' => $amount],
                ['account' => '2000', 'credit' => $amount, 'wallet_id' => $wallet->id],
            ], 'wallet.credit:'.$org->id.':'.$idempotencyKey, 'Account credit: '.$reason, $staff, $org->id);
            if ($tx->wasRecentlyCreated) {
                $wallet->forceFill(['balance' => MoneyMath::toDecimalString($wallet->balance->plus($amount))])->save();
            }

            return $tx;
        });
    }

    /** Undo a credit given in error. Refused when the customer has already spent it. */
    public function reverseCredit(LedgerTransaction $credit, string $reason): LedgerTransaction
    {
        if ($credit->type !== 'wallet.credit_granted') {
            throw ApiException::make('wallet.not_reversible', 'Only credits given by staff can be reversed here.', 422);
        }

        return DB::transaction(function () use ($credit, $reason) {
            $entry = $credit->entries()->whereNotNull('wallet_id')->firstOrFail();
            $wallet = Wallet::query()->whereKey($entry->wallet_id)->lockForUpdate()->firstOrFail();
            $done = LedgerTransaction::query()->where('reverses_transaction_id', $credit->id)->first();
            if ($done) {
                return $done; // already reversed: a repeated request changes nothing
            }
            $amount = $entry->credit;
            if ($wallet->balance->isLessThan($amount)) {
                throw ApiException::make('wallet.insufficient', 'The customer has already used part of this credit, so it cannot be reversed in full.', 409);
            }
            $tx = $this->ledger->reverse($credit, $reason);
            if ($tx->wasRecentlyCreated) {
                $wallet->forceFill(['balance' => MoneyMath::toDecimalString($wallet->balance->minus($amount))])->save();
            }

            return $tx;
        });
    }

    private function wallet(string $organizationId, string $currency, bool $allowFrozen = false): Wallet
    {
        $wallet = Wallet::query()->where(['organization_id' => $organizationId, 'currency' => $currency])->lockForUpdate()->first()
            ?? Wallet::query()->create(['organization_id' => $organizationId, 'currency' => $currency, 'balance' => '0', 'status' => 'active']);
        if ($wallet->status === 'frozen' && ! $allowFrozen) {
            throw ApiException::make('wallet.frozen', 'This account balance is frozen.', 409);
        }

        return $wallet;
    }
}
