<?php

declare(strict_types=1);

namespace App\Modules\Pricing\Services;

use Illuminate\Support\Facades\DB;

/**
 * Promotions are rows in `coupons`: kind "code" needs the customer to enter the code; kind
 * "automatic" applies by itself. A promotion matches when it is active, inside its window, for the
 * quote's currency (fixed amounts), product, plan, cycle, minimum term and country, and has
 * redemptions left. Only the best non-stackable promotion applies; stackable ones apply on top, in
 * priority order, on what is left.
 *
 * Rules that need the customer's history (new customers only, per-customer limits) are checked
 * when the organisation is known; for anonymous visitors the quote marks them "checked at checkout".
 */
final class PromotionEngine
{
    /**
     * @param  array{currency:string, cycle:string, months:int, product_id:string, plan_id:string, country:?string, organization_id:?string,
     *               plan_recurring:int, plan_setup:int, addon_recurring:int, addon_setup:int}  $ctx
     * @return array{applied: list<array<string, mixed>>, issues: list<array{code:string, message:string}>, notes: list<string>}
     */
    public function apply(array $ctx, ?string $code): array
    {
        $issues = [];
        $notes = [];
        $now = now();
        $candidates = DB::table('coupons')->where('active', true)
            ->where(fn ($q) => $q->where('kind', 'automatic')->when($code, fn ($w) => $w->orWhereRaw('code = ?::citext', [trim((string) $code)])))
            ->orderByDesc('priority')->orderBy('created_at')->get();

        if ($code && ! $candidates->contains(fn ($c) => $c->kind === 'code')) {
            $issues[] = ['code' => 'promo.not_found', 'message' => 'That promotion code is not valid.'];
        }

        $eligible = [];
        foreach ($candidates as $c) {
            $why = $this->mismatch($c, $ctx, $now);
            if ($why !== null) {
                if ($c->kind === 'code') {
                    $issues[] = ['code' => 'promo.not_applicable', 'message' => $why];
                }

                continue;
            }
            if ($c->new_customers_only && ! $ctx['organization_id']) {
                $notes[] = sprintf('%s is for new customers; this is confirmed at checkout.', $this->label($c));
            }
            if ($c->per_customer_limit && ! $ctx['organization_id']) {
                $notes[] = sprintf('%s can be used %d time%s per customer; this is confirmed at checkout.', $this->label($c), $c->per_customer_limit, $c->per_customer_limit === 1 ? '' : 's');
            }
            $eligible[] = $c;
        }

        // Best single non-stackable promotion, then every stackable one.
        $exclusive = array_values(array_filter($eligible, fn ($c) => ! $c->stackable));
        $stackable = array_values(array_filter($eligible, fn ($c) => $c->stackable));
        $remaining = ['plan_recurring' => $ctx['plan_recurring'], 'plan_setup' => $ctx['plan_setup'], 'addon_recurring' => $ctx['addon_recurring'], 'addon_setup' => $ctx['addon_setup']];
        $applied = [];
        if ($exclusive) {
            usort($exclusive, fn ($a, $b) => [$this->discount($b, $remaining, $ctx['currency'])['first'], $b->priority] <=> [$this->discount($a, $remaining, $ctx['currency'])['first'], $a->priority]);
            $applied[] = $exclusive[0];
            if ($code && $exclusive[0]->kind === 'automatic' && collect($exclusive)->contains(fn ($c) => $c->kind === 'code')) {
                $notes[] = 'Your code was not applied because a better promotion already applies. Promotions of this kind do not combine.';
            }
        }
        $result = [];
        foreach ([...$applied, ...$stackable] as $c) {
            $d = $this->discount($c, $remaining, $ctx['currency']);
            if ($d['first'] <= 0) {
                continue;
            }
            foreach ($d['taken'] as $k => $v) {
                $remaining[$k] -= $v;
            }
            $recurringPart = $d['taken']['plan_recurring'] + $d['taken']['addon_recurring'];
            $renews = ! $c->first_cycle_only && ($c->recurring_cycles === null || $c->recurring_cycles > 1);
            $result[] = [
                'id' => $c->id, 'code' => $c->code, 'name' => $this->label($c), 'description' => $c->description, 'kind' => $c->kind,
                'type' => $c->type, 'value' => $c->type === 'percent' ? rtrim(rtrim((string) $c->value, '0'), '.') : null,
                'amount_minor' => $d['first'],
                'renewal_amount_minor' => $renews ? $recurringPart : 0,
                'duration' => $c->first_cycle_only ? 'first_cycle' : ($c->recurring_cycles === null ? 'forever' : 'cycles'),
                'cycles' => $c->first_cycle_only ? 1 : $c->recurring_cycles,
                'ends_at' => $c->ends_at,
            ];
        }

        return ['applied' => $result, 'issues' => $issues, 'notes' => array_values(array_unique($notes))];
    }

    /** Why a promotion does not apply to this quote, or null when it does. */
    private function mismatch(\stdClass $c, array $ctx, $now): ?string
    {
        $label = $this->label($c);
        if ($c->starts_at && $now->lt($c->starts_at)) {
            return "{$label} has not started yet.";
        }
        if ($c->ends_at && $now->gte($c->ends_at)) {
            return "{$label} has ended.";
        }
        if ($c->type === 'fixed' && $c->currency !== $ctx['currency']) {
            return "{$label} applies to prices in {$c->currency} only.";
        }
        $to = json_decode((string) ($c->applies_to ?? 'null'), true) ?: [];
        if (! empty($to['products']) && ! in_array($ctx['product_id'], $to['products'], true)) {
            return "{$label} does not apply to this product.";
        }
        if (! empty($to['plans']) && ! in_array($ctx['plan_id'], $to['plans'], true)) {
            return "{$label} does not apply to this plan.";
        }
        if (! empty($to['cycles']) && ! in_array($ctx['cycle'], $to['cycles'], true)) {
            return "{$label} applies to these billing periods only: ".implode(', ', $to['cycles']).'.';
        }
        if ($c->min_term_months && $ctx['months'] < $c->min_term_months) {
            return "{$label} needs a billing period of at least {$c->min_term_months} months.";
        }
        $countries = json_decode((string) ($c->countries ?? 'null'), true);
        if ($countries) {
            if (! $ctx['country']) {
                return "{$label} depends on your billing country. Choose it to see the discount.";
            }
            if (! in_array(strtoupper($ctx['country']), $countries, true)) {
                return "{$label} is not available in your country.";
            }
        }
        if ($c->max_redemptions && DB::table('coupon_redemptions')->where('coupon_id', $c->id)->count() >= $c->max_redemptions) {
            return "{$label} has been fully redeemed.";
        }
        if ($ctx['organization_id']) {
            if ($c->per_customer_limit && DB::table('coupon_redemptions')->where(['coupon_id' => $c->id, 'organization_id' => $ctx['organization_id']])->count() >= $c->per_customer_limit) {
                return "You have already used {$label}.";
            }
            if ($c->new_customers_only && DB::table('services')->where('organization_id', $ctx['organization_id'])->exists()) {
                return "{$label} is for new customers only.";
            }
        }

        return null;
    }

    /**
     * Discount on the remaining amounts.
     *
     * @param  array{plan_recurring:int, plan_setup:int, addon_recurring:int, addon_setup:int}  $remaining
     * @return array{first:int, taken: array{plan_recurring:int, plan_setup:int, addon_recurring:int, addon_setup:int}}
     */
    private function discount(\stdClass $c, array $remaining, string $currency): array
    {
        $to = json_decode((string) ($c->applies_to ?? 'null'), true) ?: [];
        $parts = ['plan_recurring' => $remaining['plan_recurring'], 'plan_setup' => 0, 'addon_recurring' => 0, 'addon_setup' => 0];
        if ($c->applies_to_setup) {
            $parts['plan_setup'] = $remaining['plan_setup'];
        }
        if (! empty($to['addons'])) {
            $parts['addon_recurring'] = $remaining['addon_recurring'];
            $parts['addon_setup'] = $c->applies_to_setup ? $remaining['addon_setup'] : 0;
        }
        $base = array_sum($parts);
        if ($base <= 0) {
            return ['first' => 0, 'taken' => array_map(fn () => 0, $parts)];
        }
        $total = $c->type === 'percent'
            ? Minor::percent($base, (string) $c->value, $currency)
            : min($base, Minor::of((string) $c->value, $currency));
        // Spread the discount over the parts in proportion, the rounding remainder on the largest part.
        $taken = [];
        $given = 0;
        foreach ($parts as $k => $v) {
            $taken[$k] = intdiv($v * $total, $base);
            $given += $taken[$k];
        }
        $largest = array_search(max($parts), $parts, true);
        $taken[$largest] += $total - $given;

        return ['first' => $total, 'taken' => $taken];
    }

    private function label(\stdClass $c): string
    {
        return $c->name ?: ($c->code ? "Code {$c->code}" : 'This promotion');
    }
}
