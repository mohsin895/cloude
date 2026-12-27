<?php

declare(strict_types=1);

use App\Modules\Hosting\Models\HostingAccount;
use App\Modules\Hosting\Models\HostingPackage;
use App\Modules\Hosting\Models\HostingServer;
use App\Modules\Hosting\Panels\PanelFactory;
use App\Modules\Orders\Models\Order;
use Illuminate\Support\Str;

function hostServer(string $panel = 'cpanel', array $extra = []): HostingServer
{
    return HostingServer::query()->create(array_merge(['name' => ucfirst($panel).' SG-1', 'panel' => $panel, 'hostname' => $panel.Str::lower(Str::random(4)).'.example.test',
        'port' => ['cpanel' => 2087, 'plesk' => 8443, 'directadmin' => 2222][$panel], 'username' => 'root', 'credentials' => 'TOKEN-'.Str::random(24),
        'shared_ip' => '192.0.2.10', 'nameservers' => ['ns1.example.test', 'ns2.example.test'], 'status' => 'active', 'last_check_ok' => true, 'last_checked_at' => now(),
        'webhook_secret' => 'whsec-'.Str::random(32)], $extra));
}

function hostPackage(string $planSlug = 'plus', array $extra = []): HostingPackage
{
    return HostingPackage::query()->create(array_merge(['plan_id' => ordPlan('shared-hosting', $planSlug), 'panel' => 'cpanel', 'package_name' => 'nelsis_plus',
        'limits' => ['disk_mb' => 10240, 'bandwidth_mb' => 102400, 'databases' => 2, 'ftp_accounts' => 2], 'active' => true], $extra));
}

function hostFake(?FakePanel $panel = null): FakePanel
{
    $panel ??= new FakePanel;
    PanelFactory::fake(fn () => $panel);

    return $panel;
}

/** Orders shared hosting for $domain and pays it; returns the order id. */
function hostOrder(array $c, string $domain = 'rahman-traders.com', string $plan = 'plus'): string
{
    $id = ordPlace($c, [['kind' => 'service', 'plan_id' => ordPlan('shared-hosting', $plan), 'cycle' => 'monthly', 'domain' => $domain, 'config' => ['location' => 'sin']]])->assertCreated()->json('data.id');
    ordSandbox(ordPay($c, $id)->json('data.next.url'), 'approve')->assertOk();

    return $id;
}

function hostAccountFor(string $orderId): ?HostingAccount
{
    $service = Order::query()->findOrFail($orderId)->items()->first()?->services()->first();

    return $service ? HostingAccount::query()->where('service_id', $service->id)->first() : null;
}

function hostPortal(array $c, string $path): string
{
    return api("organizations/{$c['org']->id}/hosting/{$path}");
}

function hostH(array $c): array
{
    return ordH($c, ['Idempotency-Key' => Str::random(32)]);
}
