<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Core\Support\Money\MoneyMath;
use App\Modules\Billing\Models\RecurringInvoiceTemplate;
use App\Modules\Companies\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Recurring invoices for custom contracts (anything not sold as a catalogue subscription). A template
 * runs on its anchor day at midnight in its own timezone; each run is keyed
 * template:{id}:{run time, UTC}, so a repeated or overlapping run never issues the same invoice twice.
 */
final class RecurringInvoices
{
    public const MONTHS = ['monthly' => 1, 'quarterly' => 3, 'annual' => 12];

    public function __construct(private readonly InvoiceService $invoices) {}

    /** The first run at or after $from: the anchor day, 00:00 in the template timezone, returned in UTC. */
    public static function firstRun(CarbonImmutable $from, int $anchorDay, string $tz): CarbonImmutable
    {
        $local = $from->setTimezone($tz);
        $candidate = $local->setDate($local->year, $local->month, $anchorDay)->startOfDay();
        if ($candidate->lessThan($local)) {
            $next = $candidate->startOfMonth()->addMonthNoOverflow();
            $candidate = $next->setDate($next->year, $next->month, $anchorDay)->startOfDay();
        }

        return $candidate->utc();
    }

    public static function nextRun(CarbonImmutable $run, string $interval, int $anchorDay, string $tz): CarbonImmutable
    {
        $local = $run->setTimezone($tz)->addMonthsNoOverflow(self::MONTHS[$interval]);

        return $local->setDate($local->year, $local->month, $anchorDay)->startOfDay()->utc();
    }

    public function runDue(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $n = 0;
        foreach (RecurringInvoiceTemplate::query()->where('active', true)->where('next_run_at', '<=', $now)->orderBy('next_run_at')->limit(500)->pluck('id') as $id) {
            // Catch up at most 12 missed runs per template per pass (e.g. after an outage).
            for ($i = 0; $i < 12 && $this->runOnce((string) $id, $now); $i++) {
                $n++;
            }
        }

        return $n;
    }

    private function runOnce(string $id, CarbonImmutable $now): bool
    {
        return DB::transaction(function () use ($id, $now) {
            $t = RecurringInvoiceTemplate::query()->whereKey($id)->lockForUpdate()->first();
            if (! $t || ! $t->active || $t->next_run_at->greaterThan($now)) {
                return false;
            }
            if ($t->ends_at && $t->next_run_at->greaterThanOrEqualTo($t->ends_at)) {
                $t->forceFill(['active' => false])->save();

                return false;
            }
            $run = $t->next_run_at;
            $next = self::nextRun($run, $t->interval, $t->anchor_day, $t->timezone);
            $org = Organization::query()->findOrFail($t->organization_id);
            $inv = $this->invoices->draft($org, $t->currency, ['kind' => 'recurring', 'idempotency_key' => 'template:'.$t->id.':'.$run->format('Y-m-d\TH:i:s\Z'),
                'period_start' => $run, 'period_end' => $next, 'recurring_template_id' => $t->id, 'notes' => $t->name]);
            if ($inv->status === 'draft' && $inv->lines()->doesntExist()) {
                foreach ($t->lines as $l) {
                    $this->invoices->addLine($inv, ['kind' => 'service', 'description' => $l['description'], 'quantity' => $l['quantity'] ?? '1',
                        'unit_amount' => MoneyMath::of((string) $l['unit_amount'], $t->currency), 'tax_class' => $l['tax_class'] ?? 'standard',
                        'period_start' => $run, 'period_end' => $next, 'revenue_account' => $l['revenue_account'] ?? '4300']);
                }
            }
            $this->invoices->issue($inv, $run->addDays($t->due_days)->max($now->addDay()));
            $t->forceFill(['next_run_at' => $next])->save();

            return true;
        });
    }
}
