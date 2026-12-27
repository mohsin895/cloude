<?php

declare(strict_types=1);

namespace App\Providers;

use App\Core\Outbox\OutboxEvent;
use App\Core\Outbox\OutboxEventPublished;
use App\Core\Support\ProductionGuard;
use App\Core\Support\RateLimits;
use App\Modules\Billing\Models\Invoice;
use App\Modules\EmailServices\Services\DnsResolver;
use App\Modules\EmailServices\Services\FileDnsResolver;
use App\Modules\EmailServices\Services\SystemDnsResolver;
use App\Modules\EmailServices\Transactional\PlatformMailTransport;
use App\Modules\EmailServices\Transactional\TransactionalMailer;
use App\Modules\Integrations\Services\PublishWebhookEvents;
use App\Modules\Support\Models\Ticket;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(DnsResolver::class, function ($app) {
            // A file-backed resolver exists only for the end-to-end suite and is refused in production.
            $fixture = (string) config('nelsis.email.dns_fixture', '');

            return $fixture !== '' && ! $app->isProduction() ? new FileDnsResolver($fixture) : new SystemDnsResolver;
        });
    }

    public function boot(): void
    {
        // Catch lazy loading, silently discarded attributes and missing attributes outside production.
        Model::shouldBeStrict(! $this->app->isProduction());

        // The payment sandbox stands in for a provider and accepts approvals from a test page. It must never
        // run where real customers pay.
        if ($this->app->isProduction() && config('nelsis.payments.sandbox')) {
            throw new \RuntimeException('PAYMENTS_SANDBOX must be false in production.');
        }

        // Debug mode prints stack traces, queries and environment values to whoever triggers an error.
        if ($this->app->isProduction() && config('app.debug')) {
            throw new \RuntimeException('APP_DEBUG must be false in production.');
        }

        // Development leftovers (example secrets, default passwords, plain HTTP, mail written to a log) stop the
        // application from serving. Commands still run so `nelsis:preflight` can list what to fix, and so can
        // migrations during a deploy. NELSIS_SKIP_PRODUCTION_GUARD exists for build steps without a full environment.
        if ($this->app->isProduction() && ! $this->app->runningInConsole() && ! config('nelsis.security.skip_production_guard')) {
            $problems = ProductionGuard::inspect($this->app['config'])['errors'];
            if ($problems !== []) {
                throw new \RuntimeException('Unsafe production configuration: '.implode(' ', $problems));
            }
        }

        Mail::extend('nelsis', fn () => new PlatformMailTransport(app(TransactionalMailer::class)));

        $this->loadEnabledCurrencies();

        Password::defaults(fn () => Password::min(12)->letters()->mixedCase()->numbers()
            ->when($this->app->isProduction(), fn (Password $rule) => $rule->uncompromised()));

        RateLimiter::for('api', fn (Request $request) => $request->user()
            ? Limit::perMinute(RateLimits::n(240))->by('u:'.$request->user()->getAuthIdentifier())
            : Limit::perMinute(RateLimits::n(120))->by('ip:'.$request->ip()));

        // Request-level brake for auth endpoints. Account lockout (5 failures) and IP brute-force blocking
        // are enforced separately, so the per-email limit sits above the lockout threshold and the person
        // sees the specific "account locked" message rather than a generic one.
        RateLimiter::for('auth', function (Request $request) {
            $limits = [Limit::perMinute(20)->by('auth-ip:'.$request->ip())];
            $email = strtolower(trim((string) $request->input('email')));
            if ($email !== '') { // only requests that name an account (MFA steps carry a challenge instead)
                $limits[] = Limit::perMinute(10)->by('auth-email:'.$email);
            }

            return $limits;
        });

        RateLimiter::for('public-forms', fn (Request $request) => Limit::perHour(20)->by('form:'.$request->ip()));
        // The configuration wizard re-prices on every change, so quotes get a generous budget.
        RateLimiter::for('pricing', fn (Request $request) => Limit::perMinute(RateLimits::n(120))->by('pq:'.$request->ip()));
        RateLimiter::for('catalog', fn (Request $request) => Limit::perMinute(RateLimits::n(60))->by('cat:'.$request->ip()));
        RateLimiter::for('cart', fn (Request $request) => Limit::perMinute(RateLimits::n(120))->by('cart:'.($request->user('sanctum')?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('checkout', fn (Request $request) => Limit::perMinute(10)->by('co:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('payments', fn (Request $request) => Limit::perMinute(30)->by('pay:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('payment-notifications', fn (Request $request) => Limit::perMinute(600)->by('pn:'.$request->ip()));
        RateLimiter::for('domain-check', fn (Request $request) => Limit::perMinute(RateLimits::n(30))->by('dc:'.$request->ip()));

        $this->registerWebhookHooks();
    }

    /**
     * Webhook events. Order events come from the existing outbox; invoices and tickets record theirs here, from the model, so every
     * code path that issues, pays or voids an invoice (or opens a ticket) is covered without touching each of them.
     */
    private function registerWebhookHooks(): void
    {
        Event::listen(OutboxEventPublished::class, [PublishWebhookEvents::class, 'handle']);
        Invoice::updated(function (Invoice $inv) {
            if (! $inv->wasChanged('status')) {
                return;
            }
            $was = (string) $inv->getOriginal('status');
            $type = match (true) {
                $inv->status === 'paid' => 'invoice.paid',
                $inv->status === 'void' => 'invoice.void',
                $was === 'draft' && $inv->status !== 'draft' => 'invoice.issued',
                default => null,
            };
            if ($type !== null) {
                OutboxEvent::query()->create(['type' => $type, 'aggregate_type' => 'invoices', 'aggregate_id' => $inv->id, 'available_at' => now(), 'attempts' => 0, 'payload' => [
                    'invoice_id' => $inv->id, 'number' => $inv->number, 'status' => $inv->status, 'organization_id' => $inv->organization_id, 'currency' => $inv->currency,
                    'total' => PublishWebhookEvents::decimal((string) $inv->total->getAmount()), 'due_at' => $inv->due_at?->toIso8601String()]]);
                // A zero-total invoice goes draft → paid in one step: it was issued as well.
                if ($type === 'invoice.paid' && $was === 'draft') {
                    OutboxEvent::query()->create(['type' => 'invoice.issued', 'aggregate_type' => 'invoices', 'aggregate_id' => $inv->id, 'available_at' => now(), 'attempts' => 0, 'payload' => ['invoice_id' => $inv->id, 'number' => $inv->number, 'status' => 'paid', 'organization_id' => $inv->organization_id, 'currency' => $inv->currency, 'total' => '0.00', 'due_at' => $inv->due_at?->toIso8601String()]]);
                }
            }
        });
        Ticket::created(function (Ticket $t) {
            if (! $t->is_spam && $t->organization_id !== null) {
                OutboxEvent::query()->create(['type' => 'ticket.created', 'aggregate_type' => 'tickets', 'aggregate_id' => $t->id, 'available_at' => now(), 'attempts' => 0, 'payload' => [
                    'ticket_id' => $t->id, 'number' => $t->number, 'priority' => $t->priority, 'organization_id' => $t->organization_id]]);
            }
        });
    }

    /**
     * Currencies switched on in the database (staff console) replace the ENABLED_CURRENCIES default. Cached
     * for ten minutes; if the database is unreachable or the table is empty, the environment value stands.
     */
    private function loadEnabledCurrencies(): void
    {
        try {
            $codes = Cache::remember('nelsis:enabled-currencies', 600, function () {
                if (! Schema::hasTable('currencies')) {
                    return [];
                }

                return DB::table('currencies')->where('enabled', true)->orderBy('code')->pluck('code')->all();
            });
        } catch (\Throwable) {
            return;
        }
        $default = (string) config('nelsis.money.default_currency');
        if ($codes !== [] && in_array($default, $codes, true)) {
            config(['nelsis.money.enabled_currencies' => array_values($codes)]);
        }
    }
}
