<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Services;

use App\Modules\Hosting\Models\HostingAccount;
use App\Modules\Hosting\Models\HostingPackage;
use App\Modules\Hosting\Models\HostingServer;
use App\Modules\Provisioning\Adapters\ProvisioningAdapter;
use App\Modules\Provisioning\Models\ProvisioningJob;
use App\Modules\Provisioning\Models\Service;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Order fulfilment for plans mapped to a control panel package. Picks a tested server with room,
 * records the hosting account as "provisioning" and queues the create operation. The service becomes
 * active only when that operation confirms the account at the panel. With no usable server or no
 * domain on the order, the job goes to staff as a manual task instead.
 */
final class HostingProvisioningAdapter implements ProvisioningAdapter
{
    public function __construct(private readonly HostingOperations $operations) {}

    public function create(Service $service, ProvisioningJob $job): array
    {
        $package = HostingPackage::query()->where(['plan_id' => $service->plan_id, 'active' => true])->orderBy('created_at')->first();
        if (! $package) {
            return ['status' => 'manual', 'message' => 'No active control panel package for this plan.'];
        }
        $itemId = DB::table('order_item_services')->where('service_id', $service->id)->value('order_item_id');
        $domain = $itemId ? strtolower((string) DB::table('order_items')->where('id', $itemId)->value('domain')) : '';
        if (! $package->reseller && $domain === '') {
            return ['status' => 'manual', 'message' => 'The order has no domain for this hosting account.'];
        }

        return DB::transaction(function () use ($service, $package, $domain) {
            $account = HostingAccount::query()->where('service_id', $service->id)->lockForUpdate()->first();
            if ($account && in_array($account->status, ['active', 'provisioning'], true)) {
                $op = DB::table('hosting_operations')->where(['hosting_account_id' => $account->id, 'action' => 'create'])->orderByDesc('created_at')->value('id');

                return $account->status === 'active'
                    ? ['status' => 'succeeded', 'provider_ref' => $account->panel_username]
                    : ['status' => 'pending', 'operation_id' => $op, 'message' => 'Already being created.'];
            }
            $server = $account?->hosting_server_id && $account->status === 'failed'
                ? HostingServer::query()->where('status', 'active')->find($account->hosting_server_id)
                : null;
            $server ??= self::pickServer($package, $service->location_id);
            if (! $server) {
                return ['status' => 'manual', 'message' => 'No tested control panel server with free capacity for this plan.'];
            }
            $org = DB::table('organizations as o')->leftJoin('users as u', 'u.id', '=', 'o.owner_id')->where('o.id', $service->organization_id)->first(['o.name', 'o.billing_email', 'u.email']);
            $email = (string) ($org->billing_email ?: ($org->email ?: config('nelsis.hosting.contact_email_fallback')));
            $domain = $domain !== '' ? $domain : Str::slug((string) $org->name).'-reseller.invalid';
            $username = $account->panel_username ?? self::username($domain, $server);
            $account ??= new HostingAccount(['service_id' => $service->id]);
            $account->forceFill([
                'organization_id' => $service->organization_id, 'hosting_server_id' => $server->id, 'hosting_package_id' => $package->id, 'panel' => $server->panel,
                'status' => 'provisioning', 'is_reseller' => $package->reseller, 'panel_username' => $username, 'primary_domain' => $domain, 'package_ref' => $package->package_name,
                'contact_email' => $email, 'limits' => $package->limits, 'disk_limit_mb' => $package->limits['disk_mb'] ?? null,
                'bandwidth_limit_mb' => $package->limits['bandwidth_mb'] ?? null, 'status_message' => null,
            ])->save();
            $attempt = DB::table('hosting_operations')->where(['hosting_account_id' => $account->id, 'action' => 'create'])->count() + 1;
            $op = $this->operations->enqueue($server, $account, 'create', [
                'username' => $username, 'domain' => $domain, 'email' => $email, 'package' => $package->package_name, 'limits' => $package->limits,
                'reseller' => $package->reseller, 'ip' => $server->shared_ip,
            ], ['password' => Passwords::generate()], "create:{$account->id}:{$attempt}");

            return ['status' => 'pending', 'operation_id' => $op->id, 'message' => "Creating {$username} on {$server->name}."];
        });
    }

    public static function pickServer(HostingPackage $package, ?string $locationId): ?HostingServer
    {
        $candidates = HostingServer::query()->where(['panel' => $package->panel, 'status' => 'active', 'last_check_ok' => true])
            ->when($package->server_ids, fn ($q, $ids) => $q->whereIn('id', $ids))
            ->when($locationId, fn ($q, $loc) => $q->where(fn ($w) => $w->where('location_id', $loc)->orWhereNull('location_id')))
            ->get();

        return $candidates->map(fn (HostingServer $s) => [$s, HostingAccount::query()->where('hosting_server_id', $s->id)->whereNotIn('status', ['terminated', 'failed'])->count()])
            ->filter(fn ($x) => $x[0]->max_accounts === null || $x[1] < $x[0]->max_accounts)
            ->sortBy(fn ($x) => [$locationId && $x[0]->location_id === $locationId ? 0 : 1, $x[1]])
            ->map(fn ($x) => $x[0])->first();
    }

    /** 8 characters (DirectAdmin's limit), starting with a letter, unique on the server. */
    public static function username(string $domain, HostingServer $server): string
    {
        $base = preg_replace('/[^a-z0-9]/', '', strtolower(explode('.', $domain)[0])) ?: 'site';
        $base = ctype_alpha($base[0]) ? $base : 's'.$base;
        for ($i = 0; $i < 50; $i++) {
            $candidate = substr($base, 0, 6).strtolower(Str::random(2));
            $candidate = preg_replace('/[^a-z0-9]/', 'x', $candidate) ?? $candidate;
            if (in_array(substr($candidate, 0, 4), ['test', 'virt', 'root', 'admi'], true)) {
                $candidate = 'n'.substr($candidate, 1);
            }
            if (! HostingAccount::query()->where(['hosting_server_id' => $server->id, 'panel_username' => $candidate])->whereNotIn('status', ['terminated', 'failed'])->exists()) {
                return $candidate;
            }
        }

        return 'n'.strtolower(Str::random(7));
    }
}
