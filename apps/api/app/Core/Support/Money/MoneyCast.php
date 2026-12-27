<?php

declare(strict_types=1);

namespace App\Core\Support\Money;

use Brick\Money\Context\CustomContext;
use Brick\Money\Money;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Casts a DECIMAL(19,4) column to Brick\Money\Money using the sibling currency column.
 *
 *   'amount' => MoneyCast::class.':currency'
 *
 * Floats are rejected on write: only Money instances, integers or numeric strings are accepted.
 * A Money whose currency differs from the row's currency column is rejected.
 *
 * @implements CastsAttributes<Money|null, Money|string|int|float|null>
 */
final class MoneyCast implements CastsAttributes
{
    public function __construct(private readonly string $currencyColumn = 'currency') {}

    public function get(Model $model, string $key, mixed $value, array $attributes): ?Money
    {
        if ($value === null) {
            return null;
        }
        $currency = $attributes[$this->currencyColumn] ?? null;
        if (! is_string($currency) || strlen($currency) !== 3) {
            throw new InvalidArgumentException("Cannot cast {$key}: currency column {$this->currencyColumn} is empty.");
        }

        return Money::of((string) $value, $currency, self::context());
    }

    /** @return array<string, string|null> */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        if ($value === null) {
            return [$key => null];
        }
        if (is_float($value)) {
            throw new InvalidArgumentException("Float given for money attribute {$key}; use a numeric string or Money.");
        }
        if ($value instanceof Money) {
            $currency = $attributes[$this->currencyColumn] ?? null;
            if ($currency !== null && $currency !== $value->getCurrency()->getCurrencyCode()) {
                throw new InvalidArgumentException("Currency mismatch on {$key}: row is {$currency}, value is {$value->getCurrency()}.");
            }

            return [
                $key => (string) $value->getAmount()->toScale(MoneyMath::STORAGE_SCALE),
                $this->currencyColumn => $value->getCurrency()->getCurrencyCode(),
            ];
        }
        if (is_string($value) ? ! preg_match('/^-?\d{1,15}(\.\d{1,4})?$/', $value) : ! is_int($value)) {
            throw new InvalidArgumentException("Invalid money value for {$key}.");
        }

        return [$key => (string) $value];
    }

    public static function context(): CustomContext
    {
        return new CustomContext(MoneyMath::STORAGE_SCALE);
    }
}
