<?php

declare(strict_types=1);

namespace App\Modules\Pricing\Services;

use Illuminate\Support\Facades\DB;

/**
 * Picks the tax rule for a billing country (and optional region) and a tax class. Rules are entered by
 * staff; with no matching rule no tax line is added and the quote says tax is settled at checkout,
 * never a guessed rate.
 *
 * Specificity: a rule for the exact region beats a country-wide rule; a rule for the class beats a
 * rule for every class; then the higher priority wins.
 */
final class TaxResolver
{
    /** @var array<string, \stdClass|null> */
    private array $memo = [];

    public function rule(?string $country, ?string $region, string $taxClass): ?\stdClass
    {
        if (! $country) {
            return null;
        }
        $key = strtoupper($country).'|'.($region ?? '').'|'.$taxClass;
        if (array_key_exists($key, $this->memo)) {
            return $this->memo[$key];
        }
        $today = now()->toDateString();

        return $this->memo[$key] = DB::table('tax_rates')
            ->where('active', true)->where('country_code', strtoupper($country))
            ->where('effective_from', '<=', $today)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $today))
            ->where(fn ($q) => $q->whereNull('region')->when($region, fn ($w) => $w->orWhere('region', $region)))
            ->where(fn ($q) => $q->whereNull('tax_class')->orWhere('tax_class', $taxClass))
            ->orderByRaw('region IS NULL')->orderByRaw('tax_class IS NULL')->orderByDesc('priority')
            ->first();
    }
}
