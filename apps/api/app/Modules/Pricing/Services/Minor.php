<?php

declare(strict_types=1);

namespace App\Modules\Pricing\Services;

use App\Core\Support\Money\MoneyMath;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Integer minor-unit arithmetic for quotes. Every line is rounded to the currency's minor unit once,
 * then sums, discounts and taxes work on integers, so the lines a customer sees always add up to the
 * totals shown.
 */
final class Minor
{
    /** A DECIMAL(19,4) amount × quantity, rounded half-up to minor units. */
    public static function of(string $amount, string $currency, int $quantity = 1): int
    {
        return MoneyMath::toMinor(MoneyMath::rounded(MoneyMath::of($amount, $currency)->multipliedBy($quantity)));
    }

    /** percent% of an integer amount, rounded half-up. */
    public static function percent(int $minor, string $percent, string $currency): int
    {
        if ($minor === 0) {
            return 0;
        }

        return MoneyMath::toMinor(MoneyMath::rounded(MoneyMath::percentOf(MoneyMath::fromMinor($minor, $currency), $percent)));
    }

    /** The tax contained in a tax-inclusive amount: amount − amount × 100 / (100 + rate). */
    public static function includedTax(int $minor, string $rate, string $currency): int
    {
        if ($minor === 0) {
            return 0;
        }
        $net = MoneyMath::rounded(MoneyMath::fromMinor($minor, $currency)->multipliedBy('100', RoundingMode::HalfUp)->dividedBy(BigDecimal::of('100')->plus($rate), RoundingMode::HalfUp));

        return $minor - MoneyMath::toMinor($net);
    }
}
