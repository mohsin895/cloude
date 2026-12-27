<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

/*
 * Scheduler (run `php artisan schedule:work` locally, or a cron entry calling `schedule:run` each minute).
 * Every job uses onOneServer() so several app servers can run the scheduler.
 */
Schedule::command('outbox:relay')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('ads:resend-pending')->everyTenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('horizon:snapshot')->everyFiveMinutes()->onOneServer();
Schedule::command('analytics:partitions')->dailyAt('01:10')->onOneServer();
Schedule::command('sanctum:prune-expired --hours=24')->daily()->onOneServer();
Schedule::call(fn () => DB::table('idempotency_keys')->where('expires_at', '<', now())->delete())
    ->name('idempotency:prune')->hourly()->onOneServer();
Schedule::command('queue:prune-failed --hours=720')->daily()->onOneServer();
Schedule::command('nelsis:orders:expire-unpaid')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('nelsis:carts:sweep')->hourly()->withoutOverlapping()->onOneServer();
Schedule::command('nelsis:billing:run')->hourlyAt(5)->withoutOverlapping(55)->onOneServer();
// Hosting control panels (Phase 09): retries that are due, and hourly usage/status refreshes.
Schedule::command('nelsis:hosting:dispatch')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('nelsis:domains:dispatch')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('nelsis:domains:sync')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('nelsis:domains:remind')->dailyAt('07:10')->withoutOverlapping()->onOneServer();
Schedule::command('nelsis:email:dispatch')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('nelsis:email:sync')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('nelsis:compute:dispatch')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('nelsis:compute:sync')->hourlyAt(35)->withoutOverlapping()->onOneServer();
Schedule::command('nelsis:compute:meter-gpu')->hourlyAt(5)->withoutOverlapping()->onOneServer();
Schedule::command('nelsis:compute:prune')->dailyAt('03:40')->withoutOverlapping()->onOneServer();
Schedule::command('nelsis:hosting:sync')->hourlyAt(20)->withoutOverlapping()->onOneServer();
Schedule::command('nelsis:payments:reconcile')->everyTenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('nelsis:payments:health')->everyFiveMinutes()->withoutOverlapping()->onOneServer();

// Phase 14: reminders, SLA and chat housekeeping, incident announcements.
Schedule::command('nelsis:notifications:scan')->hourlyAt(20)->withoutOverlapping(50)->onOneServer();
Schedule::command('nelsis:support:sweep')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('nelsis:status:announce')->everyMinute()->withoutOverlapping()->onOneServer();
// Management (Phase 16): affiliate commission accrual and approval expiry.
Schedule::command('nelsis:affiliates:accrue')->dailyAt('02:20')->withoutOverlapping()->onOneServer();
Schedule::command('nelsis:approvals:expire')->hourlyAt(25)->withoutOverlapping()->onOneServer();

// Phase 17: integrations. Health checks run every minute but each connection is only checked when its interval (a setting) has passed.
Schedule::command('nelsis:integrations:check')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('nelsis:webhooks:deliver')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('nelsis:integrations:prune')->dailyAt('03:40')->onOneServer();
