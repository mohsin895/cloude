<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Services;

use App\Core\Support\Money\MoneyMath;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Models\Payment;
use App\Modules\Provisioning\Models\Service;
use App\Modules\Subscriptions\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Automated customer notices for payments, renewals, expiry and provisioning.
 *
 * Event-driven ones (payment confirmed or failed, service ready or failed, renewal completed or past due)
 * are fired from model observers; time-driven ones (expiry, upcoming renewal, invoices coming due or
 * overdue) by scan(), run hourly. Every notice carries a dedupe key built from the thing and the stage, so
 * a repeated event, a retried job or an overlapping scan never sends the same notice twice; a stage the
 * scan was late for is sent once, at the latest stage reached.
 */
final class LifecycleNotifications
{
    /** The billing run already emails invoice reminders (Phase 8); these add the other channels. */
    private const NOT_EMAIL = ['in_app', 'sms', 'push', 'whatsapp'];

    public function __construct(private readonly Notifier $notifier) {}

    // ---- event-driven ----------------------------------------------------------------------------

    public function paymentSucceeded(Payment $p): void
    {
        $this->notifier->sendToOrganization($p->organization_id, 'payment.received', ['amount' => $this->money($p)], 'payment.received:'.$p->id);
    }

    public function paymentFailed(Payment $p): void
    {
        $this->notifier->sendToOrganization($p->organization_id, 'payment.failed', ['amount' => $this->money($p), 'reason' => mb_substr((string) ($p->failure_reason ?: 'declined by the provider'), 0, 160)], 'payment.failed:'.$p->id);
    }

    public function serviceReady(Service $s): void
    {
        $this->notifier->sendToOrganization($s->organization_id, 'provisioning.completed', ['service' => $this->serviceName($s->id), 'service_id' => $s->id], 'provisioning.completed:'.$s->id);
    }

    public function serviceFailed(Service $s): void
    {
        $this->notifier->sendToOrganization($s->organization_id, 'provisioning.failed', ['service' => $this->serviceName($s->id), 'service_id' => $s->id], 'provisioning.failed:'.$s->id.':'.now()->format('YmdH'));
    }

    public function renewed(Subscription $sub): void
    {
        $this->notifier->sendToOrganization($sub->organization_id, 'renewal.completed', [
            'service' => $this->serviceName($sub->service_id), 'service_id' => $sub->service_id, 'date' => $this->date($sub->current_period_end),
        ], 'renewal.completed:'.$sub->id.':'.$sub->current_period_end->getTimestamp());
    }

    public function renewalFailed(Subscription $sub): void
    {
        $this->notifier->sendToOrganization($sub->organization_id, 'renewal.failed', [
            'service' => $this->serviceName($sub->service_id), 'service_id' => $sub->service_id, 'reason' => 'the renewal invoice is overdue',
        ], 'renewal.failed:'.$sub->id.':'.($sub->past_due_at?->getTimestamp() ?? $sub->current_period_end->getTimestamp()));
    }

    // ---- time-driven -----------------------------------------------------------------------------

    /** @return array<string, int> notices queued per kind (notices already sent are not counted) */
    public function scan(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $count = ['service.expiring' => 0, 'service.expired' => 0, 'renewal.upcoming' => 0, 'invoice.due_soon' => 0, 'invoice.overdue' => 0, 'domain.expiring' => 0, 'renewal.failed' => 0];

        $subs = fn () => DB::table('subscriptions')->whereIn('status', ['active', 'past_due', 'suspended', 'expired', 'trialing']);

        // Services that will not renew by themselves.
        foreach ($subs()->where('auto_renew', false)->whereBetween('current_period_end', [$now, $now->addDays(14)])->get() as $s) {
            $days = (int) ceil($now->diffInSeconds(CarbonImmutable::parse($s->current_period_end), false) / 86400);
            $stage = $this->stage($days, [1, 3, 7, 14]);
            $count['service.expiring'] += $this->notifier->sendToOrganization($s->organization_id, 'service.expiring', [
                'service' => $this->serviceName($s->service_id), 'service_id' => $s->service_id, 'days' => max(1, $days), 'date' => $this->date(CarbonImmutable::parse($s->current_period_end)),
            ], "service.expiring:{$s->id}:".CarbonImmutable::parse($s->current_period_end)->getTimestamp().":{$stage}");
        }
        foreach ($subs()->where('auto_renew', false)->whereBetween('current_period_end', [$now->subDays(30), $now])->get() as $s) {
            $count['service.expired'] += $this->notifier->sendToOrganization($s->organization_id, 'service.expired', [
                'service' => $this->serviceName($s->service_id), 'service_id' => $s->service_id, 'date' => $this->date(CarbonImmutable::parse($s->current_period_end)),
            ], "service.expired:{$s->id}:".CarbonImmutable::parse($s->current_period_end)->getTimestamp());
        }
        // Automatic renewals coming up.
        foreach ($subs()->where('auto_renew', true)->where('status', 'active')->whereBetween('current_period_end', [$now, $now->addDays(7)])->get() as $s) {
            $days = (int) ceil($now->diffInSeconds(CarbonImmutable::parse($s->current_period_end), false) / 86400);
            $stage = $this->stage($days, [1, 7]);
            $count['renewal.upcoming'] += $this->notifier->sendToOrganization($s->organization_id, 'renewal.upcoming', [
                'service' => $this->serviceName($s->service_id), 'service_id' => $s->service_id, 'date' => $this->date(CarbonImmutable::parse($s->current_period_end)),
            ], "renewal.upcoming:{$s->id}:".CarbonImmutable::parse($s->current_period_end)->getTimestamp().":{$stage}");
        }
        // Invoices.
        foreach (Invoice::query()->whereIn('status', ['unpaid', 'partially_paid'])->whereBetween('due_at', [$now, $now->addDays(3)])->get() as $inv) {
            $days = (int) ceil($now->diffInSeconds($inv->due_at, false) / 86400);
            $count['invoice.due_soon'] += $this->notifier->sendToOrganization($inv->organization_id, 'invoice.due_soon', $this->invoiceContext($inv), "invoice.due_soon:{$inv->id}:".$this->stage($days, [1, 3]), self::NOT_EMAIL);
        }
        foreach (Invoice::query()->where('status', 'overdue')->whereNotNull('due_at')->where('due_at', '<=', $now->subDay())->where('due_at', '>=', $now->subDays(60))->get() as $inv) {
            $late = (int) floor($inv->due_at->diffInSeconds($now) / 86400);
            $stage = max(array_filter([1, 7, 14, 30], fn (int $t) => $late >= $t) ?: [1]);
            $count['invoice.overdue'] += $this->notifier->sendToOrganization($inv->organization_id, 'invoice.overdue', $this->invoiceContext($inv), "invoice.overdue:{$inv->id}:{$stage}", self::NOT_EMAIL);
        }
        // Renewal invoices that went unpaid: the subscription is past due (set by the billing run).
        foreach (DB::table('subscriptions')->where('status', 'past_due')->where('past_due_at', '>=', $now->subDays(7))->get() as $s) {
            $count['renewal.failed'] += $this->notifier->sendToOrganization($s->organization_id, 'renewal.failed', [
                'service' => $this->serviceName($s->service_id), 'service_id' => $s->service_id, 'reason' => 'the renewal invoice is overdue',
            ], "renewal.failed:{$s->id}:".CarbonImmutable::parse($s->past_due_at)->getTimestamp());
        }
        // Domains that do not renew automatically.
        foreach (DB::table('domains')->where('auto_renew', false)->whereIn('status', ['active', 'expiring'])->whereBetween('expires_at', [$now, $now->addDays(30)])->get() as $d) {
            $days = (int) ceil($now->diffInSeconds(CarbonImmutable::parse($d->expires_at), false) / 86400);
            $count['domain.expiring'] += $this->notifier->sendToOrganization($d->organization_id, 'domain.expiring', [
                'domain' => $d->fqdn, 'days' => max(1, $days), 'date' => $this->date(CarbonImmutable::parse($d->expires_at)),
            ], "domain.expiring:{$d->id}:".CarbonImmutable::parse($d->expires_at)->getTimestamp().':'.$this->stage($days, [1, 7, 14, 30]));
        }

        return $count;
    }

    // ---- helpers ---------------------------------------------------------------------------------

    /** The smallest threshold that the remaining days have reached: 5 days left with [1,3,7,14] is stage 7. */
    private function stage(int $daysLeft, array $thresholds): int
    {
        sort($thresholds);
        foreach ($thresholds as $t) {
            if ($daysLeft <= $t) {
                return $t;
            }
        }

        return end($thresholds);
    }

    /** @return array<string, string> */
    private function invoiceContext(Invoice $inv): array
    {
        return ['number' => (string) $inv->number, 'invoice_id' => $inv->id, 'amount' => $inv->currency.' '.MoneyMath::toDecimalString(MoneyMath::of((string) $inv->total->getAmount(), $inv->currency)), 'due' => $this->date($inv->due_at)];
    }

    private function money(Payment $p): string
    {
        return $p->currency.' '.MoneyMath::toDecimalString($p->amount);
    }

    private function date(?CarbonImmutable $d): string
    {
        return $d ? $d->utc()->format('j M Y') : '';
    }

    private function serviceName(string $serviceId): string
    {
        return (string) (DB::table('services as s')->join('plans as p', 'p.id', '=', 's.plan_id')->where('s.id', $serviceId)->selectRaw('coalesce(s.label, p.name) as name')->value('name') ?? 'Your service');
    }
}
