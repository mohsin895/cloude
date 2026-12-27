<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * Exchange rates entered by staff (or imported), used only for reporting: invoices keep their own
 * currency and customers are never charged at a converted price. A rate is the newest one in effect at
 * the given time; the inverse pair is used when only that direction exists. No rate → null, and reports
 * show the amount as unconverted rather than guessing.
 */
final class FxRates
{
    public static function rate(string $from, string $to, ?\DateTimeInterface $at = null): ?string
    {
        $from = strtoupper($from);
        $to = strtoupper($to);
        if ($from === $to) {
            return '1';
        }
        $at ??= now();
        $direct = DB::table('exchange_rates')->where(['base_currency' => $from, 'quote_currency' => $to])->where('fetched_at', '<=', $at)->orderByDesc('fetched_at')->value('rate');
        if ($direct !== null) {
            return (string) BigDecimal::of((string) $direct)->toScale(8, RoundingMode::HalfUp);
        }
        $inverse = DB::table('exchange_rates')->where(['base_currency' => $to, 'quote_currency' => $from])->where('fetched_at', '<=', $at)->orderByDesc('fetched_at')->value('rate');

        return $inverse !== null ? (string) BigDecimal::one()->dividedBy((string) $inverse, 8, RoundingMode::HalfUp) : null;
    }

    /** Convert a decimal amount; null when no rate exists. */
    public static function convert(string $amount, string $from, string $to, ?\DateTimeInterface $at = null): ?string
    {
        $rate = self::rate($from, $to, $at);

        return $rate === null ? null : (string) BigDecimal::of($amount)->multipliedBy($rate)->toScale(4, RoundingMode::HalfUp);
    }
}
