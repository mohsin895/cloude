<?php

declare(strict_types=1);

namespace App\Modules\Orders\Services;

use App\Core\Exceptions\ApiException;
use App\Core\Support\Money\MoneyMath;
use App\Modules\Billing\Services\InvoiceNumberAllocator;
use App\Modules\Domains\Services\DomainProduct;
use App\Modules\Domains\Services\DomainProvisioningAdapter;
use App\Modules\Domains\Services\DomainStateMachine;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Notifications\ServicesActive;
use App\Modules\Provisioning\Adapters\AdapterRegistry;
use App\Modules\Provisioning\Jobs\RunProvisioningJob;
use App\Modules\Provisioning\Models\ProvisioningJob;
use App\Modules\Provisioning\Models\Service;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * paid → processing → provisioning → active (or failed).
 *
 * start() creates one service per ordered instance (and the domain record for domain items) with a
 * provisioning job each, keyed so a repeated run creates nothing twice. Jobs run through the
 * provider's adapter; with no automation (today, every provider) they wait in the admin console and
 * staff complete or fail them. Services only become active on an adapter's success or a staff
 * confirmation — never by assumption. Subscriptions start when the service is active.
 */
final class Fulfilment
{
    public function __construct(private readonly OrderStateMachine $states, private readonly AdapterRegistry $adapters) {}

    public function start(string $orderId): void
    {
        $jobs = DB::transaction(function () use ($orderId) {
            /** @var Order|null $order */
            $order = Order::query()->whereKey($orderId)->lockForUpdate()->first();
            if (! $order || $order->status !== 'paid' || $order->held_at) {
                return [];
            }
            $this->states->transition($order, 'processing', null, 'Setting up your services');
            $jobs = [];
            foreach ($order->items()->where('status', 'pending')->get() as $item) {
                try {
                    // Savepoint per item: a failure leaves nothing half-created for that item.
                    $jobs = array_merge($jobs, DB::transaction(function () use ($order, $item) {
                        $created = $this->createServices($order, $item);
                        $item->forceFill(['status' => 'provisioning'])->save();

                        return $created;
                    }));
                } catch (ApiException $e) {
                    $item->forceFill(['status' => 'failed', 'failure_reason' => $e->getMessage()])->save();
                    OrderStateMachine::event($order, 'item.failed', "{$item->description}: {$e->getMessage()}", ['item_id' => $item->id]);
                }
            }
            if ($jobs !== []) {
                $this->states->transition($order, 'provisioning', null, 'Provisioning started');
            }
            $this->recompute($order);

            return $jobs;
        });
        DB::afterCommit(function () use ($jobs) {
            foreach ($jobs as $id) {
                RunProvisioningJob::dispatch($id);
            }
        });
    }

    /** Run one job through its adapter. */
    public function run(string $jobId): void
    {
        /** @var ProvisioningJob|null $job */
        $job = DB::transaction(function () use ($jobId) {
            $job = ProvisioningJob::query()->whereKey($jobId)->lockForUpdate()->first();
            if (! $job || ! in_array($job->status, ['queued', 'retrying'], true) || ($job->response['mode'] ?? null) === 'manual') {
                return null;
            }
            $job->forceFill(['status' => 'running', 'attempts' => $job->attempts + 1, 'started_at' => now()])->save();

            return $job;
        });
        if (! $job) {
            return;
        }
        $service = Service::query()->findOrFail($job->service_id);
        if ($job->action === 'renew') {
            $this->runRenewal($job, $service);

            return;
        }
        try {
            $result = $this->adapters->for($service)->create($service, $job);
        } catch (Throwable $e) {
            $result = ['status' => 'failed', 'message' => 'The provider returned an error: '.$e->getMessage()];
        }

        match ($result['status']) {
            'succeeded' => $this->completeService($service, ['provider_ref' => $result['provider_ref'] ?? null], null, 'Provisioned automatically.'),
            'failed' => $this->failService($service, (string) ($result['message'] ?? 'Provisioning failed.'), null),
            // An automated adapter accepted the work and will report back (hosting panels run as queued operations).
            'pending' => DB::transaction(function () use ($job, $service, $result) {
                $job->forceFill(['status' => 'running', 'response' => ['mode' => 'automated', 'operation_id' => $result['operation_id'] ?? null, 'message' => $result['message'] ?? null]])->save();
                $item = $this->itemFor($service);
                if ($item && ! $item->order->events()->where('type', 'provisioning.automated')->where('data->item_id', $item->id)->exists()) {
                    OrderStateMachine::event($item->order_id, 'provisioning.automated', "{$item->description}: setting up your account on the control panel.", ['item_id' => $item->id]);
                }
            }),
            default => DB::transaction(function () use ($job, $service, $result) {
                $job->forceFill(['status' => 'queued', 'response' => ['mode' => 'manual', 'message' => $result['message'] ?? null]])->save();
                $item = $this->itemFor($service);
                if ($item && ! $item->order->events()->where('type', 'provisioning.manual')->where('data->item_id', $item->id)->exists()) {
                    OrderStateMachine::event($item->order_id, 'provisioning.manual', "{$item->description}: our team is setting this up. You will get an email when it is ready.", ['item_id' => $item->id]);
                }
            }),
        };
    }

    /**
     * Staff (or an adapter) confirm an item is set up.
     *
     * @param  array{provider_ref?:?string, label?:?string, registrar_ref?:?string, expires_at?:?string}  $data
     */
    public function completeItem(OrderItem $item, array $data, StaffUser $staff, ?string $note = null): void
    {
        if (! in_array($item->status, ['provisioning', 'failed'], true)) {
            throw ApiException::make('order.item_state', 'Only items being provisioned can be completed.', 409);
        }
        if ($item->kind === 'domain_renew') {
            // Staff renewed it with the registry by hand and confirm the new expiry date they saw there.
            $d = DB::table('domains')->where(['fqdn' => $item->domain, 'organization_id' => $item->order->organization_id])->first() ?? throw ApiException::make('order.item_state', 'The domain no longer exists.', 409);
            $expires = ! empty($data['expires_at']) ? CarbonImmutable::parse($data['expires_at']) : ($d->expires_at ? CarbonImmutable::parse($d->expires_at)->addYears((int) $item->years) : null);
            DB::table('domains')->where('id', $d->id)->update(['expires_at' => $expires, 'last_renewed_at' => now(), 'updated_at' => now()]);
            if (in_array($d->status, ['expired', 'expiring'], true)) {
                DomainStateMachine::move($d->id, 'active', 'renewed by staff');
            }
            $this->renewalCompleted($item->id);
            if ($note) {
                OrderStateMachine::event($item->order_id, 'item.note', $note, ['item_id' => $item->id], internal: true, actor: $staff);
            }

            return;
        }
        foreach ($item->services()->where('services.status', '!=', 'active')->get() as $service) {
            $this->completeService($service, $data, $staff, $note);
        }
    }

    public function failItem(OrderItem $item, string $reason, StaffUser $staff): void
    {
        if ($item->status !== 'provisioning') {
            throw ApiException::make('order.item_state', 'Only items being provisioned can be marked as failed.', 409);
        }
        if ($item->kind === 'domain_renew') {
            $this->renewalFailed($item->id, $reason);

            return;
        }
        foreach ($item->services()->whereNotIn('services.status', ['active', 'failed'])->get() as $service) {
            $this->failService($service, $reason, $staff);
        }
    }

    public function retryItem(OrderItem $item, StaffUser $staff): void
    {
        $jobs = DB::transaction(function () use ($item, $staff) {
            $item = OrderItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            if ($item->status !== 'failed') {
                throw ApiException::make('order.item_state', 'Only failed items can be retried.', 409);
            }
            $order = Order::query()->whereKey($item->order_id)->lockForUpdate()->firstOrFail();
            if ($item->services()->count() === 0) {
                // It failed before services were created (for example a domain conflict): start again.
                $item->forceFill(['status' => 'pending', 'failure_reason' => null])->save();
                $jobs = $this->createServices($order, $item);
            } else {
                $jobs = [];
                foreach ($item->services()->where('services.status', 'failed')->get() as $service) {
                    $n = ProvisioningJob::query()->where('service_id', $service->id)->where('action', 'create')->count() + 1;
                    $service->forceFill(['status' => 'provisioning'])->save();
                    $jobs[] = ProvisioningJob::query()->create(['service_id' => $service->id, 'action' => 'create', 'status' => 'queued', 'attempts' => 0,
                        'idempotency_key' => 'service:'.$service->id.':create:'.$n, 'requested_by_type' => $staff->getMorphClass(), 'requested_by_id' => $staff->id])->id;
                }
            }
            $item->forceFill(['status' => 'provisioning', 'failure_reason' => null])->save();
            OrderStateMachine::event($order, 'item.retry', "Provisioning retried for {$item->description}.", ['item_id' => $item->id], actor: $staff);
            if ($order->status === 'failed') {
                $this->states->transition($order, 'provisioning', $staff, 'Provisioning retried', manual: true);
            }

            return $jobs;
        });
        DB::afterCommit(function () use ($jobs) {
            foreach ($jobs as $id) {
                RunProvisioningJob::dispatch($id);
            }
        });
    }

    /** Settle the order status from its items. */
    public function recompute(Order $order): void
    {
        $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
        if (! in_array($order->status, ['processing', 'provisioning', 'failed'], true)) {
            return;
        }
        $statuses = $order->items()->pluck('status')->all();
        $open = array_intersect($statuses, ['pending', 'provisioning']) !== [];
        if (! $open && in_array('failed', $statuses, true)) {
            if ($order->status !== 'failed') {
                $this->states->transition($order, 'failed', null, 'One or more services could not be set up');
                OrderStateMachine::event($order, 'order.attention', 'Something could not be set up. Our team has been alerted and will contact you.');
            }

            return;
        }
        if (! $open && in_array('active', $statuses, true)) {
            if ($order->status === 'failed') {
                // A registrar confirmed late (after staff were alerted): the order is back in progress, then complete.
                $this->states->transition($order, 'provisioning', null, 'The registrar confirmed the item after all', manual: true);
            }
            $this->states->transition($order, 'active', null, 'All services are active', manual: true);
            DB::afterCommit(fn () => $order->placedBy()->first()?->notify(new ServicesActive($order)));
        }
    }

    /** @return list<string> provisioning job ids */
    private function createServices(Order $order, OrderItem $item): array
    {
        $jobs = [];
        if ($item->kind === 'domain_renew') {
            return $this->createRenewal($order, $item);
        }
        $instances = $item->kind === 'service' ? $item->quantity : 1;
        $plan = $item->kind === 'service'
            ? DB::table('plans')->where('id', $item->plan_id)->first(['id', 'product_id', 'name'])
            : DomainProduct::plan();
        if (! $plan) {
            throw ApiException::make('fulfilment.plan_missing', 'The product for this item no longer exists. Our team will contact you.', 409);
        }
        $account = DB::table('plan_provider_mappings')->where(['plan_id' => $plan->id, 'active' => true])
            ->where(fn ($q) => $q->whereNull('location_id')->orWhere('location_id', $item->location_id))->orderByRaw('location_id IS NULL')->value('provider_account_id');

        for ($i = 1; $i <= $instances; $i++) {
            if (DB::table('order_item_services')->where(['order_item_id' => $item->id, 'instance' => $i])->exists()) {
                continue;
            }
            $label = $item->domain ?? $plan->name.($instances > 1 ? " #{$i}" : '');
            $service = Service::query()->create([
                'organization_id' => $order->organization_id, 'product_id' => $plan->product_id, 'plan_id' => $plan->id, 'provider_account_id' => $account,
                'location_id' => $item->location_id, 'status' => 'provisioning', 'label' => $label,
            ]);
            $item->services()->attach($service->id, ['id' => strtolower((string) Str::ulid()), 'instance' => $i]);
            if ($i === 1) {
                $item->forceFill(['service_id' => $service->id])->save();
            }
            if ($item->kind !== 'service') {
                $this->createDomain($order, $item, $service);
            }
            $jobs[] = ProvisioningJob::query()->create([
                'service_id' => $service->id, 'action' => 'create', 'status' => 'queued', 'attempts' => 0,
                'idempotency_key' => 'order_item:'.$item->id.':'.$i.':create', 'request' => ['order' => $order->number, 'kind' => $item->kind, 'domain' => $item->domain, 'item_id' => $item->id, 'years' => $item->years, 'config' => array_diff_key((array) $item->config, ['auth_code_enc' => 1])],
            ])->id;
        }

        return $jobs;
    }

    /** @return list<string> */
    private function createRenewal(Order $order, OrderItem $item): array
    {
        $d = DB::table('domains')->where(['fqdn' => (string) $item->domain, 'organization_id' => $order->organization_id])->first();
        if (! $d || ! in_array($d->status, ['active', 'expiring', 'expired'], true)) {
            throw ApiException::make('fulfilment.domain_missing', "{$item->domain} cannot be renewed any more. Our team will contact you.", 409);
        }
        $n = ProvisioningJob::query()->where('idempotency_key', 'like', "order_item:{$item->id}:renew:%")->count() + 1;
        $item->forceFill(['service_id' => $d->service_id])->save();

        return [ProvisioningJob::query()->create([
            'service_id' => $d->service_id, 'action' => 'renew', 'status' => 'queued', 'attempts' => 0, 'idempotency_key' => "order_item:{$item->id}:renew:{$n}",
            'request' => ['order' => $order->number, 'kind' => 'domain_renew', 'domain' => $item->domain, 'item_id' => $item->id, 'years' => $item->years],
        ])->id];
    }

    private function runRenewal(ProvisioningJob $job, Service $service): void
    {
        $item = OrderItem::query()->with('order')->find((string) (($job->request ?? [])['item_id'] ?? '')) ?? throw ApiException::make('fulfilment.item_missing', 'The order item is gone.', 409);
        try {
            $result = app(DomainProvisioningAdapter::class)->renew($service, $job, $item);
        } catch (Throwable $e) {
            $result = ['status' => 'failed', 'message' => 'The registrar returned an error: '.$e->getMessage()];
        }
        if ($result['status'] === 'failed') {
            $this->renewalFailed($item->id, (string) ($result['message'] ?? 'Renewal failed.'));

            return;
        }
        $mode = $result['status'] === 'pending' ? 'automated' : 'manual';
        DB::transaction(function () use ($job, $item, $result, $mode) {
            $job->forceFill(['status' => $mode === 'automated' ? 'running' : 'queued', 'response' => ['mode' => $mode, 'operation_id' => $result['operation_id'] ?? null, 'message' => $result['message'] ?? null]])->save();
            if (! $item->order->events()->where('type', 'provisioning.'.$mode)->where('data->item_id', $item->id)->exists()) {
                OrderStateMachine::event($item->order_id, 'provisioning.'.$mode, $mode === 'automated' ? "{$item->description}: renewing with the registrar." : "{$item->description}: our team is completing this renewal.", ['item_id' => $item->id]);
            }
        });
    }

    private function createDomain(Order $order, OrderItem $item, Service $service): void
    {
        $fqdn = (string) $item->domain;
        if (DB::table('domains')->where('fqdn', $fqdn)->exists()) {
            throw ApiException::make('fulfilment.domain_exists', "{$fqdn} is already registered in our system.", 409);
        }
        $tld = DB::table('tlds')->get()->sortByDesc(fn ($t) => strlen($t->tld))->first(fn ($t) => str_ends_with($fqdn, $t->tld));
        DB::table('domains')->insert([
            'id' => strtolower((string) Str::ulid()), 'service_id' => $service->id, 'organization_id' => $order->organization_id, 'fqdn' => $fqdn,
            'tld_id' => $tld->id, 'status' => $item->kind === 'domain_transfer' ? 'pending_transfer_in' : 'pending_registration',
            'auto_renew' => true, 'locked' => true, 'privacy' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @param  array{provider_ref?:?string, label?:?string, registrar_ref?:?string, expires_at?:?string}  $data */
    /** An automated adapter confirmed the service exists at the provider (never called on a guess). */
    public function adapterCompleted(Service $service, ?string $providerRef, ?string $label = null, array $extra = []): void
    {
        $this->completeService($service, ['provider_ref' => $providerRef, 'label' => $label] + $extra, null, 'Provisioned automatically and confirmed by the provider.');
    }

    /** A renewal item: the registrar's own read-back shows the new expiry (DomainOperations calls this only then). */
    public function renewalCompleted(string $itemId): void
    {
        DB::transaction(function () use ($itemId) {
            $item = OrderItem::query()->with('order')->whereKey($itemId)->lockForUpdate()->first();
            if (! $item || $item->status === 'active') {
                return;
            }
            ProvisioningJob::query()->whereIn('status', ['queued', 'running', 'retrying', 'failed'])->where('action', 'renew')->where('idempotency_key', 'like', "order_item:{$item->id}:renew:%")
                ->update(['status' => 'succeeded', 'finished_at' => now(), 'error' => null]);
            $item->forceFill(['status' => 'active', 'activated_at' => now(), 'failure_reason' => null])->save();
            OrderStateMachine::event($item->order_id, 'item.active', "{$item->description} is done.", ['item_id' => $item->id]);
            $this->recompute($item->order);
        });
    }

    public function renewalFailed(string $itemId, string $reason): void
    {
        DB::transaction(function () use ($itemId, $reason) {
            $item = OrderItem::query()->with('order')->whereKey($itemId)->lockForUpdate()->first();
            if (! $item || $item->status === 'active') {
                return;
            }
            ProvisioningJob::query()->whereIn('status', ['queued', 'running', 'retrying'])->where('action', 'renew')->where('idempotency_key', 'like', "order_item:{$item->id}:renew:%")
                ->update(['status' => 'failed', 'error' => $reason, 'finished_at' => now()]);
            $item->forceFill(['status' => 'failed', 'failure_reason' => $reason])->save();
            OrderStateMachine::event($item->order_id, 'item.failed', "{$item->description} could not be completed.", ['item_id' => $item->id]);
            OrderStateMachine::event($item->order_id, 'item.failed_detail', $reason, ['item_id' => $item->id], internal: true);
            $this->recompute($item->order);
        });
    }

    /** An automated adapter gave up: the service is marked failed and staff see the reason. */
    public function adapterFailed(Service $service, string $reason): void
    {
        $this->failService($service, $reason, null);
    }

    private function completeService(Service $service, array $data, ?StaffUser $staff, ?string $note): void
    {
        DB::transaction(function () use ($service, $data, $staff, $note) {
            $service = Service::query()->whereKey($service->id)->lockForUpdate()->firstOrFail();
            if ($service->status === 'active') {
                return;
            }
            ProvisioningJob::query()->where('service_id', $service->id)->where('action', 'create')->whereIn('status', ['queued', 'running', 'retrying', 'failed'])
                ->update(['status' => 'succeeded', 'finished_at' => now(), 'error' => null, 'response' => json_encode(['completed_by' => $staff ? 'staff' : 'adapter', 'note' => $note])]);
            $service->forceFill(['status' => 'active', 'activated_at' => now(), 'provider_ref' => $data['provider_ref'] ?? $service->provider_ref,
                'label' => ($data['label'] ?? null) ?: $service->label])->save();

            $item = $this->itemFor($service);
            if (! $item) {
                return;
            }
            if ($item->kind === 'service') {
                $this->subscribe($service, $item);
            } else {
                $years = max(1, (int) $item->years);
                DB::table('domains')->where('service_id', $service->id)->update([
                    'status' => 'active', 'registrar_ref' => $data['registrar_ref'] ?? null, 'registered_at' => now(),
                    'expires_at' => ! empty($data['expires_at']) ? CarbonImmutable::parse($data['expires_at']) : now()->addYears($years), 'updated_at' => now(),
                ]);
            }
            $done = $item->services()->where('services.status', '!=', 'active')->doesntExist();
            if ($done) {
                $item->forceFill(['status' => 'active', 'activated_at' => now(), 'failure_reason' => null])->save();
                OrderStateMachine::event($item->order_id, 'item.active', "{$item->description} is ready.", ['item_id' => $item->id], actor: $staff);
            }
            if ($note) {
                OrderStateMachine::event($item->order_id, 'item.note', $note, ['item_id' => $item->id], internal: true, actor: $staff);
            }
            $this->recompute($item->order);
        });
    }

    private function failService(Service $service, string $reason, ?StaffUser $staff): void
    {
        DB::transaction(function () use ($service, $reason, $staff) {
            $service = Service::query()->whereKey($service->id)->lockForUpdate()->firstOrFail();
            ProvisioningJob::query()->where('service_id', $service->id)->where('action', 'create')->whereIn('status', ['queued', 'running', 'retrying'])
                ->update(['status' => 'failed', 'error' => $reason, 'finished_at' => now()]);
            $service->forceFill(['status' => 'failed'])->save();
            $item = $this->itemFor($service);
            if (! $item) {
                return;
            }
            $item->forceFill(['status' => 'failed', 'failure_reason' => $reason])->save();
            OrderStateMachine::event($item->order_id, 'item.failed', "{$item->description} could not be set up.", ['item_id' => $item->id]);
            OrderStateMachine::event($item->order_id, 'item.failed_detail', $reason, ['item_id' => $item->id], internal: true, actor: $staff);
            $this->recompute($item->order);
        });
    }

    private function subscribe(Service $service, OrderItem $item): void
    {
        if (DB::table('subscriptions')->where('service_id', $service->id)->exists()) {
            return;
        }
        $priceId = $item->plan_price_id ?? DB::table('plan_prices')->where(['plan_id' => $item->plan_id, 'cycle' => $item->cycle, 'currency' => $item->currency])->orderByDesc('effective_from')->value('id');
        if (! $priceId) {
            OrderStateMachine::event($item->order_id, 'subscription.missing', "No catalogue price to renew {$item->description}; set up its renewal by hand.", ['item_id' => $item->id], internal: true);

            return;
        }
        $months = (int) DB::table('billing_cycles')->where('code', $item->cycle)->value('months');
        $start = CarbonImmutable::now();
        // Hourly services are billed monthly in arrears (calendar months in the billing timezone).
        $end = $months === 0
            ? $start->setTimezone(InvoiceNumberAllocator::timezone())->startOfMonth()->addMonthNoOverflow()->utc()
            : $start->addMonthsNoOverflow($months);
        DB::table('subscriptions')->insert([
            'id' => strtolower((string) Str::ulid()), 'service_id' => $service->id, 'organization_id' => $service->organization_id,
            'plan_price_id' => $priceId, 'cycle' => $item->cycle, 'currency' => $item->currency,
            'amount' => MoneyMath::toDecimalString(MoneyMath::rounded($item->renewal_amount->dividedBy(max(1, $item->quantity), RoundingMode::HalfUp))),
            'status' => 'active', 'current_period_start' => $start, 'current_period_end' => $end, 'next_due_at' => $end, 'auto_renew' => true,
            'plan_id' => $item->plan_id, 'billing_model' => $months === 0 ? 'hourly_arrears' : 'advance', 'renewal_invoiced_for' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function itemFor(Service $service): ?OrderItem
    {
        $id = DB::table('order_item_services')->where('service_id', $service->id)->value('order_item_id');

        return $id ? OrderItem::query()->with('order')->find($id) : null;
    }
}
