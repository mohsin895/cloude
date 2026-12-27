<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Core\Exceptions\ApiException;
use App\Core\Support\Money\MoneyMath;
use App\Modules\Billing\Models\LedgerAccount;
use App\Modules\Billing\Models\LedgerTransaction;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The only way money moves in the books: a balanced, append-only double-entry transaction.
 *
 *   $poster->post('payment.received', 'BDT', [
 *       ['account' => '1000', 'debit'  => MoneyMath::of('1150.00', 'BDT')],
 *       ['account' => '1100', 'credit' => MoneyMath::of('1150.00', 'BDT')],
 *   ], idempotencyKey: 'payment:'.$payment->id, reference: $payment, organizationId: $org->id);
 *
 * Balance is checked here and again by the database at COMMIT (deferred constraint trigger). Re-posting
 * with the same idempotency key returns the existing transaction instead of posting twice.
 */
final class LedgerPoster
{
    /**
     * @param  list<array{account:string, debit?:Money, credit?:Money, wallet_id?:string|null}>  $lines
     */
    public function post(string $type, string $currency, array $lines, string $idempotencyKey, string $description = '', ?Model $reference = null, ?string $organizationId = null): LedgerTransaction
    {
        if (count($lines) < 2) {
            throw new InvalidArgumentException('A ledger transaction needs at least two lines.');
        }
        $debits = MoneyMath::zero($currency);
        $credits = MoneyMath::zero($currency);
        foreach ($lines as $line) {
            $amount = $line['debit'] ?? $line['credit'] ?? null;
            if (! $amount instanceof Money || isset($line['debit'], $line['credit']) || ! $amount->isPositive()) {
                throw new InvalidArgumentException('Each line needs exactly one positive debit or credit.');
            }
            if ($amount->getCurrency()->getCurrencyCode() !== $currency) {
                throw new InvalidArgumentException('All lines must be in the transaction currency.');
            }
            isset($line['debit']) ? $debits = $debits->plus($amount) : $credits = $credits->plus($amount);
        }
        if (! $debits->isEqualTo($credits)) {
            throw ApiException::make('ledger.unbalanced', "Debits ({$debits}) and credits ({$credits}) differ.", 422);
        }

        return DB::transaction(function () use ($type, $currency, $lines, $idempotencyKey, $description, $reference, $organizationId) {
            $existing = LedgerTransaction::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                return $existing;
            }
            $accounts = LedgerAccount::query()->whereIn('code', array_column($lines, 'account'))->pluck('id', 'code');

            $tx = LedgerTransaction::query()->create([
                'type' => $type,
                'reference_type' => $reference?->getMorphClass(),
                'reference_id' => $reference?->getKey(),
                'organization_id' => $organizationId,
                'currency' => $currency,
                'description' => $description !== '' ? $description : $type,
                'occurred_at' => now(),
                'idempotency_key' => $idempotencyKey,
            ]);
            foreach ($lines as $line) {
                $accountId = $accounts[$line['account']] ?? throw new InvalidArgumentException("Unknown ledger account {$line['account']}.");
                $tx->entries()->create([
                    'ledger_account_id' => $accountId,
                    'organization_id' => $organizationId,
                    'wallet_id' => $line['wallet_id'] ?? null,
                    'currency' => $currency,
                    'debit' => isset($line['debit']) ? MoneyMath::toDecimalString($line['debit']) : '0',
                    'credit' => isset($line['credit']) ? MoneyMath::toDecimalString($line['credit']) : '0',
                ]);
            }

            return $tx;
        });
    }

    /**
     * Correct a posted transaction with its mirror image (debits become credits). The original stays
     * untouched; the reversal links to it and each transaction can be reversed only once.
     */
    public function reverse(LedgerTransaction $original, string $reason, ?Model $reference = null): LedgerTransaction
    {
        return DB::transaction(function () use ($original, $reason, $reference) {
            $existing = LedgerTransaction::query()->where('reverses_transaction_id', $original->id)->first();
            if ($existing) {
                return $existing;
            }
            $tx = LedgerTransaction::query()->create([
                'type' => $original->type.'.reversal', 'reference_type' => $reference?->getMorphClass() ?? $original->reference_type,
                'reference_id' => $reference?->getKey() ?? $original->reference_id, 'organization_id' => $original->organization_id,
                'currency' => $original->currency, 'description' => 'Reversal: '.$reason, 'occurred_at' => now(),
                'idempotency_key' => 'reversal:'.$original->id, 'reverses_transaction_id' => $original->id,
            ]);
            foreach ($original->entries()->get() as $e) {
                $tx->entries()->create([
                    'ledger_account_id' => $e->ledger_account_id, 'organization_id' => $e->organization_id, 'wallet_id' => $e->wallet_id,
                    'currency' => $e->currency, 'debit' => $e->credit, 'credit' => $e->debit,
                ]);
            }

            return $tx;
        });
    }
}
