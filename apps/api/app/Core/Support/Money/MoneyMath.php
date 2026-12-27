<?php

declare(strict_types=1);

namespace App\Core\Support\Money;

use Brick\Math\RoundingMode;
use Brick\Money\Currency;
use Brick\Money\Money;

/**
 * Money helpers. Storage keeps 4 decimal places; customer-facing amounts are rounded half-up to the
 * currency's minor unit (2 for BDT and USD) once, at the point a document is issued.
 */
final class MoneyMath
{
    public const STORAGE_SCALE = 4;

    public static function of(string|int $amount, string $currency): Money
    {
        return Money::of($amount, $currency, MoneyCast::context(), RoundingMode::HalfUp);
    }

    public static function zero(string $currency): Money
    {
        return self::of(0, $currency);
    }

    /** Rounded to the currency's minor unit (what appears on an invoice). */
    public static function rounded(Money $money): Money
    {
        return Money::of($money->getAmount(), $money->getCurrency(), roundingMode: RoundingMode::HalfUp);
    }

    /** Integer minor units for the public API contract (amount_minor). */
    public static function toMinor(Money $money): int
    {
        return self::rounded($money)->getMinorAmount()->toInt();
    }

    public static function fromMinor(int $minor, string $currency): Money
    {
        return Money::ofMinor($minor, $currency, MoneyCast::context());
    }

    /** Decimal string at storage scale, for queries and audit snapshots. */
    public static function toDecimalString(Money $money): string
    {
        return (string) $money->getAmount()->toScale(self::STORAGE_SCALE);
    }

    /** Decimal string at the currency's own scale ("1667.50" for BDT, "1667" for JPY): the form payment providers expect. */
    public static function toProviderDecimal(Money $money): string
    {
        return (string) self::rounded($money)->getAmount()->toScale(self::minorDigits($money->getCurrency()->getCurrencyCode()));
    }

    public static function minorDigits(string $currency): int
    {
        return Currency::of($currency)->getDefaultFractionDigits();
    }

    /**
     * Percentage of an amount, e.g. VAT. $percent is a decimal string such as "15.0000".
     * Result keeps storage scale; round with rounded() when issuing.
     */
    public static function percentOf(Money $money, string $percent): Money
    {
        return $money->multipliedBy($percent, RoundingMode::HalfUp)->dividedBy(100, RoundingMode::HalfUp);
    }

    /** @return array{amount_minor:int, currency:string} */
    public static function toApi(Money $money): array
    {
        return ['amount_minor' => self::toMinor($money), 'currency' => $money->getCurrency()->getCurrencyCode()];
    }
}
