<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Billing\Models\BillingEntity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Gapless, per-entity, per-year invoice numbers (e.g. NCL-2026-000042). Numbers are taken with a row
 * lock inside the caller's transaction, so a rolled-back invoice also rolls back its number.
 * Must be called inside DB::transaction(); issuing an invoice is the only caller.
 */
final class InvoiceNumberAllocator
{
    /**
     * The year is the calendar year in the billing timezone, so an invoice issued at 01:00 on 1 January
     * in Dhaka (still 31 December in UTC) is numbered in the new year.
     *
     * @param  'invoice'|'credit_note'  $kind
     */
    public function next(BillingEntity $entity, ?int $year = null, string $kind = 'invoice'): string
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Invoice numbers must be allocated inside a database transaction.');
        }
        $year ??= (int) now()->setTimezone(self::timezone())->format('Y');

        DB::table('invoice_sequences')->insertOrIgnore([
            'id' => strtolower((string) Str::ulid()), 'billing_entity_id' => $entity->id, 'year' => $year, 'kind' => $kind,
            'last_number' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $row = DB::table('invoice_sequences')->where(['billing_entity_id' => $entity->id, 'year' => $year, 'kind' => $kind])->lockForUpdate()->first();
        $number = (int) $row->last_number + 1;
        DB::table('invoice_sequences')->where('id', $row->id)->update(['last_number' => $number, 'updated_at' => now()]);

        return sprintf($kind === 'credit_note' ? 'CN-%s-%d-%06d' : '%s-%d-%06d', $entity->invoice_prefix, $year, $number);
    }

    /** Always a valid IANA identifier (it is also used inside SQL `AT TIME ZONE`). */
    public static function timezone(): string
    {
        $tz = (string) (config('nelsis.billing.timezone') ?: config('nelsis.display_timezone', 'UTC'));

        return in_array($tz, timezone_identifiers_list(), true) ? $tz : 'UTC';
    }
}
