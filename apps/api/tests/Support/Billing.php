<?php

declare(strict_types=1);

/*
 * Helpers for the billing tests (Phase 08), on top of the ordering helpers.
 */

use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Services\Reconciliation;
use App\Modules\Billing\Services\WalletService;
use App\Modules\Companies\Models\Organization;
use App\Modules\Orders\Models\Order;
use App\Modules\Subscriptions\Models\Subscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** A paid, provisioned VPS order; returns the live subscription. */
function billSubscription(array $c, array $item = []): Subscription
{
    $id = ordPlace($c, [ordVps($item)])->assertCreated()->json('data.id');
    ordSandbox(ordPay($c, $id)->json('data.next.url'), 'approve')->assertOk();
    $itemId = Order::query()->findOrFail($id)->items()->value('id');
    test()->postJson(api("staff/orders/{$id}/items/{$itemId}/complete"), ['confirm' => true], ordStaff('support')['h'])->assertOk();

    return Subscription::query()->where('organization_id', $c['org']->id)->latest()->firstOrFail();
}

/** Account credit granted by a staff member (posts to the ledger). */
function billCredit(Organization $org, int $minor, string $currency = 'BDT'): void
{
    app(WalletService::class)->grantCredit($org, $currency, $minor, 'Test credit', test()->staff('billing'), Str::random(20));
}

/** A new session for the same customer (sessions expire when a test moves the clock forward). */
function billFresh(array $c): array
{
    app('auth')->forgetGuards();
    $c['token'] = test()->signIn($c['user']);

    return $c;
}

function billH(array $c): array
{
    return ordH($c, ['Idempotency-Key' => Str::random(32)]);
}

function billPortal(array $c, string $path): string
{
    return api("organizations/{$c['org']->id}/billing/{$path}");
}

/** Every reconciliation check passes. */
function billAssertBooksBalance(): void
{
    $report = app(Reconciliation::class)->integrity();
    $failed = collect($report['checks'])->reject(fn ($c) => $c['ok'])->map(fn ($c) => $c['key'].': '.$c['detail'].' '.json_encode($c['rows']))->values()->all();
    expect($failed)->toBe([]);
}

function billOpenInvoices(string $subId): int
{
    return Invoice::query()->where('subscription_id', $subId)->whereIn('status', ['unpaid', 'partially_paid', 'overdue'])->count();
}

function billLedgerCount(string $type): int
{
    return DB::table('ledger_transactions')->where('type', $type)->count();
}
