<?php

declare(strict_types=1);

namespace App\Modules\Notifications;

use App\Modules\Notifications\Services\LifecycleNotifications;
use App\Modules\Notifications\Services\Notifier;
use App\Modules\Payments\Models\Payment;
use App\Modules\Provisioning\Models\Service;
use App\Modules\Subscriptions\Models\Subscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

/**
 * Listens to the models that mark business events instead of adding calls inside billing and provisioning
 * code: a notification problem can never roll back or fail the thing that caused it.
 */
final class NotificationsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $after = static function (callable $fn): void {
            DB::afterCommit(static fn () => Notifier::quietly(static fn () => $fn(app(LifecycleNotifications::class))));
        };

        Payment::updated(function (Payment $p) use ($after) {
            if (! $p->wasChanged('status')) {
                return;
            }
            match ($p->status) {
                'succeeded' => $after(fn (LifecycleNotifications $n) => $n->paymentSucceeded($p)),
                'failed' => $after(fn (LifecycleNotifications $n) => $n->paymentFailed($p)),
                default => null,
            };
        });

        Service::updated(function (Service $s) use ($after) {
            if (! $s->wasChanged('status')) {
                return;
            }
            $was = (string) $s->getOriginal('status');
            if ($s->status === 'active' && in_array($was, ['pending', 'provisioning'], true)) {
                $after(fn (LifecycleNotifications $n) => $n->serviceReady($s));
            } elseif ($s->status === 'failed') {
                $after(fn (LifecycleNotifications $n) => $n->serviceFailed($s));
            }
        });

        Subscription::updated(function (Subscription $sub) use ($after) {
            if ($sub->wasChanged('current_period_end') && $sub->status === 'active' && $sub->current_period_end > $sub->getOriginal('current_period_end')) {
                $after(fn (LifecycleNotifications $n) => $n->renewed($sub));
            }
        });
    }
}
