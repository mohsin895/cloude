<?php

declare(strict_types=1);

namespace App\Core\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;

/**
 * Schema conventions shared by all migrations.
 *
 *  money('amount')          DECIMAL(19,4). Always paired with a currency column. Never float/double.
 *  currencyCode('currency') CHAR(3) ISO 4217, FK → currencies.code (ON DELETE RESTRICT).
 *  countryCode('country')   CHAR(2) ISO 3166-1 alpha-2, FK → countries.code (ON DELETE RESTRICT).
 *
 * Timestamps use timestampTz / timestampsTz (PostgreSQL timestamptz) and are stored in UTC.
 */
final class BlueprintMacros
{
    public static function register(): void
    {
        if (Blueprint::hasMacro('money')) {
            return;
        }

        Blueprint::macro('money', function (string $column): ColumnDefinition {
            /** @var Blueprint $this */
            return $this->decimal($column, 19, 4);
        });

        Blueprint::macro('currencyCode', function (string $column = 'currency'): ColumnDefinition {
            /** @var Blueprint $this */
            $definition = $this->char($column, 3);
            $this->foreign($column)->references('code')->on('currencies')->restrictOnDelete()->cascadeOnUpdate();

            return $definition;
        });

        Blueprint::macro('countryCode', function (string $column = 'country_code'): ColumnDefinition {
            /** @var Blueprint $this */
            $definition = $this->char($column, 2);
            $this->foreign($column)->references('code')->on('countries')->restrictOnDelete()->cascadeOnUpdate();

            return $definition;
        });
    }
}
