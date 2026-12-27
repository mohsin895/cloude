<?php

declare(strict_types=1);

namespace App\Modules\Domains\Services;

use App\Modules\Pricing\Services\Minor;
use App\Modules\Pricing\Services\TaxResolver;
use Illuminate\Support\Facades\DB;

/**
 * Prices a domain registration or transfer from `tld_prices`, in the same quote shape as the plan
 * pricing engine so the cart can treat both alike.
 *
 * A multi-year price uses the TLD's own row for that term when staff set one; otherwise the first
 * year at the register (or transfer) price plus the remaining years at the renewal price. With no
 * price row the domain cannot be ordered — nothing is invented. Availability is whatever the
 * connected registrar reports; with no registrar it is "unknown" and our team confirms it after
 * payment.
 */
final class DomainPricer
{
    public function __construct(private readonly TaxResolver $tax) {}

    /** @return array<string, mixed> quote in the QuoteCalculator shape */
    public function quote(string $fqdn, string $action, int $years, string $currency, ?string $country): array
    {
        $fqdn = strtolower(trim($fqdn));
        $cur = strtoupper($currency);
        $issues = [];
        $warnings = [];
        if (! preg_match('/^(?=.{4,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9-]{2,63})+$/', $fqdn)) {
            return $this->fail('domain.invalid', 'Enter a full domain name such as example.com.');
        }
        $tld = DB::table('tlds')->where('active', true)->get()->sortByDesc(fn ($t) => strlen($t->tld))->first(fn ($t) => str_ends_with($fqdn, $t->tld));
        if (! $tld) {
            return $this->fail('domain.tld_unsupported', 'We do not offer this domain extension.');
        }
        if ($years < $tld->min_years || $years > $tld->max_years) {
            $issues[] = ['code' => 'domain.years', 'message' => "{$tld->tld} can be registered for {$tld->min_years} to {$tld->max_years} years."];
        }
        $rows = DB::table('tld_prices')->where(['tld_id' => $tld->id, 'currency' => $cur])->get();
        $row = fn (string $a, int $y) => $rows->first(fn ($r) => $r->action === $a && (int) $r->years === $y);
        $first = $action === 'transfer' ? 'transfer' : ($action === 'renew' ? 'renew' : 'register');

        $amount = null;
        if ($action === 'renew') {
            if ($exact = $row('renew', $years)) {
                $amount = Minor::of((string) $exact->amount, $cur);
            } elseif ($one = $row('renew', 1)) {
                $amount = Minor::of((string) $one->amount, $cur) * $years;
            }
        } elseif ($exact = $row($first, $years)) {
            $amount = Minor::of((string) $exact->amount, $cur);
        } elseif (($one = $row($first, 1)) && ($years === 1 || ($renew = $row('renew', 1)))) {
            $amount = Minor::of((string) $one->amount, $cur) + ($years > 1 ? Minor::of((string) $renew->amount, $cur) * ($years - 1) : 0);
        }
        if ($amount === null) {
            $issues[] = ['code' => 'price.missing', 'message' => "{$tld->tld} has no {$first} price in {$cur}."];
        }
        $renewal = ($r = $row('renew', 1)) ? Minor::of((string) $r->amount, $cur) : 0;
        if ($tld->manual && $action !== 'renew') {
            $warnings[] = "{$tld->tld} domains are registered by our team with the registry after payment.";
        } elseif ($tld->manual) {
            $warnings[] = "{$tld->tld} renewals are completed by our team with the registry after payment.";
        }
        if ($action === 'transfer') {
            $warnings[] = 'Unlock the domain at your current registrar and have the authorization (EPP) code ready. Transfers usually add a year to the expiry date.';
        }

        $taxClass = (string) (DB::table('products')->where('kind', 'domain')->value('tax_class') ?? 'standard');
        $rule = $this->tax->rule($country, null, $taxClass);
        $tax = 0;
        $renewalTax = 0;
        $taxes = [];
        if ($rule && (float) $rule->rate_percent > 0 && $amount !== null) {
            $calc = fn (int $m) => $rule->inclusive ? Minor::includedTax($m, (string) $rule->rate_percent, $cur) : Minor::percent($m, (string) $rule->rate_percent, $cur);
            $tax = $calc($amount);
            $renewalTax = $calc($renewal);
            $taxes[] = ['name' => $rule->name, 'rate_percent' => rtrim(rtrim((string) $rule->rate_percent, '0'), '.'), 'inclusive' => (bool) $rule->inclusive, 'amount_minor' => $tax, 'renewal_amount_minor' => $renewalTax];
        }
        if (! $country) {
            $warnings[] = 'Tax is calculated from your billing address at checkout.';
        }
        $inclusive = (bool) ($rule->inclusive ?? false);
        $label = ($action === 'transfer' ? 'Domain transfer — ' : ($action === 'renew' ? 'Domain renewal — ' : 'Domain registration — ')).$fqdn.' ('.$years.' '.($years === 1 ? 'year' : 'years').')';

        return [
            'orderable' => $issues === [],
            'issues' => $issues,
            'warnings' => $warnings,
            'plan' => null, 'domain' => ['fqdn' => $fqdn, 'tld' => $tld->tld, 'action' => $action, 'years' => $years, 'manual' => (bool) $tld->manual],
            'cycle' => null, 'billing_unit' => 'year', 'months' => 12 * $years, 'currency' => $cur, 'quantity' => 1, 'country' => $country ? strtoupper($country) : null,
            'location' => null, 'contract_price' => false,
            'lines' => $amount === null ? [] : [['kind' => 'domain', 'key' => $fqdn, 'label' => $label, 'quantity' => 1, 'recurring_minor' => $amount, 'setup_minor' => 0, 'regular_minor' => null, 'note' => null]],
            'discounts' => [],
            'taxes' => $taxes,
            'totals' => $amount === null ? null : [
                'recurring_minor' => $amount, 'setup_minor' => 0, 'discount_minor' => 0, 'tax_minor' => $tax, 'tax_inclusive' => $inclusive,
                'due_today_minor' => $amount + ($inclusive ? 0 : $tax),
                'renewal_minor' => $renewal + ($inclusive ? 0 : $renewalTax),
                'monthly_equivalent_minor' => intdiv($renewal + ($inclusive ? 0 : $renewalTax), 12),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function fail(string $code, string $message): array
    {
        return ['orderable' => false, 'issues' => [['code' => $code, 'message' => $message]], 'warnings' => [], 'lines' => [], 'discounts' => [], 'taxes' => [], 'totals' => null];
    }
}
