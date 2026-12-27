<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Billing\Jobs\DeliverInvoice;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Provisioning\Models\ProvisioningJob;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\SubscriptionEngine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Late payment management, safe to run as often as wanted:
 *
 *  1. overdue      open invoices past their due date become `overdue`; their subscriptions `past_due`.
 *  2. reminders    one email per milestone (e.g. 7/3/1 days before, 1/3/7 days after the due date),
 *                  recorded in invoice_reminders (unique per invoice and milestone). When several
 *                  milestones are due at once only the latest is sent.
 *  3. suspension   renewals still unpaid `grace_days` after the due date (or after a grace extension
 *                  staff granted) suspend the service; a suspend job is queued for staff.
 *  4. termination  services suspended for `terminate_after_days` get a termination job that waits
 *                  for a member of staff to confirm — nothing is deleted automatically.
 */
final class Dunning
{
    public function __construct(private readonly SubscriptionEngine $subscriptions) {}

    /** @return array{overdue:int, reminders:int, suspended:int, terminations:int} */
    public function run(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $out = ['overdue' => 0, 'reminders' => 0, 'suspended' => 0, 'terminations' => 0];

        $out['overdue'] = Invoice::query()->whereIn('status', ['unpaid', 'partially_paid'])->where('due_at', '<', $now)->update(['status' => 'overdue', 'updated_at' => now()]);
        Subscription::query()->where('status', 'active')->whereIn('id', Invoice::query()->where('status', 'overdue')->whereNotNull('subscription_id')->select('subscription_id'))
            ->update(['status' => 'past_due', 'past_due_at' => $now, 'updated_at' => now()]);

        $before = BillingPolicy::list('reminder_days_before');
        $after = BillingPolicy::list('reminder_days_after');
        $open = Invoice::query()->whereIn('status', ['unpaid', 'partially_paid', 'overdue'])->whereNotNull('due_at')->whereNotIn('kind', ['deposit'])
            ->where('due_at', '<', $now->addDays(max($before ?: [0]) + 1))->where('due_at', '>', $now->subDays(max($after ?: [0]) + 1))->get();
        foreach ($open as $inv) {
            $due = $inv->due_at;
            $kinds = [];
            if ($due->greaterThan($now)) {
                foreach ($before as $d) {
                    if ($now->greaterThanOrEqualTo($due->subDays($d))) {
                        $kinds[$d] = "before_{$d}";
                    }
                }
                $send = $kinds ? $kinds[min(array_keys($kinds))] : null;
            } else {
                foreach ($after as $d) {
                    if ($now->greaterThanOrEqualTo($due->addDays($d))) {
                        $kinds[$d] = "after_{$d}";
                    }
                }
                $send = $kinds ? $kinds[max(array_keys($kinds))] : null;
            }
            if (! $send) {
                continue;
            }
            $inserted = [];
            foreach ($kinds as $kind) {
                $inserted[$kind] = DB::table('invoice_reminders')->insertOrIgnore(['id' => strtolower((string) Str::ulid()),
                    'invoice_id' => $inv->id, 'kind' => $kind, 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            }
            if (($inserted[$send] ?? 0) === 1) {
                DeliverInvoice::dispatch($inv->id, false, str_starts_with($send, 'after') ? 'overdue' : 'upcoming');
                $out['reminders']++;
            }
        }

        $grace = BillingPolicy::int('grace_days');
        $late = Invoice::query()->where('status', 'overdue')->where('kind', 'renewal')->whereNotNull('subscription_id')->where('due_at', '<', $now->subDays($grace))->pluck('subscription_id')->unique();
        foreach ($late as $subId) {
            DB::transaction(function () use ($subId, $now, &$out) {
                $sub = Subscription::query()->whereKey($subId)->lockForUpdate()->first();
                if (! $sub || in_array($sub->status, ['suspended', 'cancelled', 'expired'], true) || ($sub->grace_until && $sub->grace_until->greaterThan($now))) {
                    return;
                }
                $this->subscriptions->suspend($sub, 'overdue');
                $out['suspended']++;
            });
        }

        $terminateAfter = BillingPolicy::int('terminate_after_days');
        foreach (Subscription::query()->where('status', 'suspended')->where('suspended_at', '<', $now->subDays($terminateAfter))->get() as $sub) {
            $job = ProvisioningJob::query()->firstOrCreate(['idempotency_key' => "service:{$sub->service_id}:terminate:nonpayment:{$sub->suspended_at?->getTimestamp()}"], [
                'service_id' => $sub->service_id, 'action' => 'terminate', 'status' => 'queued', 'attempts' => 0,
                'request' => ['reason' => "Unpaid for {$terminateAfter} days after suspension", 'mode' => 'manual', 'requires_confirmation' => true],
            ]);
            $out['terminations'] += $job->wasRecentlyCreated ? 1 : 0;
        }

        return $out;
    }
}
