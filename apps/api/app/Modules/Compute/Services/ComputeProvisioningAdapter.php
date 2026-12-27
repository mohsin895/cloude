<?php

declare(strict_types=1);

namespace App\Modules\Compute\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Compute\Providers\ComputeFactory;
use App\Modules\Providers\Models\ProviderAccount;
use App\Modules\Provisioning\Adapters\ProvisioningAdapter;
use App\Modules\Provisioning\Models\ProvisioningJob;
use App\Modules\Provisioning\Models\Service;
use App\Modules\Servers\Models\Server;
use Illuminate\Support\Facades\DB;

/**
 * Order fulfilment for plans with a compute profile. Creates the server record (pending), reserves
 * GPUs, and queues the create operation. The service turns active only when the provider's own read-back
 * confirms the server (ComputeOperations::afterCreate). Anything we cannot do safely goes to staff as a
 * manual job: dedicated hardware (a cost commitment), no provider capacity, a missing hostname or image.
 */
final class ComputeProvisioningAdapter implements ProvisioningAdapter
{
    public function __construct(private readonly ComputeOperations $operations, private readonly GpuAllocator $gpus) {}

    public function create(Service $service, ProvisioningJob $job): array
    {
        $existing = Server::query()->where('service_id', $service->id)->first();
        if ($existing && in_array($existing->status, ['active', 'rescue', 'suspended'], true)) {
            return ['status' => 'succeeded', 'provider_ref' => $existing->provider_ref];
        }
        $profile = $this->profile($service);
        if (! $profile) {
            return ['status' => 'manual', 'message' => 'No active compute profile for this plan and location.'];
        }
        $spec = (array) json_decode((string) $profile->spec, true);
        // the profile decides which provider account serves this plan; the service row records it
        if ($service->provider_account_id !== $profile->provider_account_id) {
            DB::table('services')->where('id', $service->id)->update(['provider_account_id' => $profile->provider_account_id]);
            $service->provider_account_id = $profile->provider_account_id;
        }
        if ($profile->kind === 'dedicated') {
            return ['status' => 'manual', 'message' => 'Dedicated hardware is ordered and linked by staff.'];
        }
        $account = ProviderAccount::query()->with('provider')->find($profile->provider_account_id);
        if (! $account || $account->status !== 'active' || ! ComputeFactory::supports((string) $account->provider?->adapter)) {
            return ['status' => 'manual', 'message' => 'The provider account is not available for automated provisioning.'];
        }
        $caps = ComputeFactory::for($account)->capabilities();
        if (! ($caps['create'] ?? false)) {
            return ['status' => 'manual', 'message' => ucfirst((string) $account->provider?->name).' servers are created by staff (the integration cannot create them).'];
        }
        if ($profile->kind === 'gpu' && ! ($caps['gpu'] ?? false)) {
            return ['status' => 'manual', 'message' => 'This provider integration cannot allocate GPUs.'];
        }
        $item = $this->orderConfig($service);
        $c = (array) ($item['compute'] ?? []);
        $hostname = strtolower(trim((string) ($c['hostname'] ?? '')));
        $osId = (string) ($c['os_template_id'] ?? ($spec['default_os_template_id'] ?? ''));
        if (! ComputeValidation::hostname($hostname)) {
            return ['status' => 'manual', 'message' => 'The order has no valid hostname.'];
        }
        $os = DB::table('os_templates')->where(['id' => $osId, 'active' => true, 'provider_account_id' => $profile->provider_account_id])->first();
        if (! $os) {
            return ['status' => 'manual', 'message' => 'The chosen operating system is not available at this provider.'];
        }

        try {
            return DB::transaction(function () use ($service, $profile, $spec, $hostname, $os, $c) {
                $server = $existing = Server::query()->where('service_id', $service->id)->lockForUpdate()->first();
                $server ??= new Server(['service_id' => $service->id]);
                $server->forceFill([
                    'organization_id' => $service->organization_id, 'hostname' => $hostname, 'os_template_id' => $os->id, 'virtualization' => $profile->kind === 'vds' ? 'vds' : 'kvm',
                    'vcpu' => (int) ($spec['vcpu'] ?? 1), 'ram_mb' => (int) ($spec['ram_mb'] ?? 1024), 'disk_gb' => (int) ($spec['disk_gb'] ?? 10), 'provider_account_id' => $profile->provider_account_id,
                    'location_id' => $service->location_id ?? $profile->location_id, 'compute_profile_id' => $profile->id, 'kind' => $profile->kind, 'managed' => true,
                    'status' => $existing?->status === 'failed' ? 'failed' : 'pending', 'status_message' => null,
                    'bandwidth_limit_gb' => isset($spec['bandwidth_gb']) ? (int) $spec['bandwidth_gb'] : null,
                ])->save();
                $this->keys($server, $service->organization_id, (array) ($c['ssh_key_ids'] ?? []));
                if ($profile->kind === 'gpu') {
                    $this->gpus->allocate($server, $profile->provider_account_id, (string) ($spec['gpu_model_id'] ?? ''), max(1, (int) ($spec['gpu_count'] ?? 1)));
                }
                $attempt = DB::table('compute_operations')->where(['server_id' => $server->id, 'action' => 'create'])->count() + 1;
                $op = $this->operations->enqueue($server, 'create', ['os_template_id' => $os->id], [], "create:{$server->id}:{$attempt}");

                return ['status' => 'pending', 'operation_id' => $op->id, 'message' => "Creating {$hostname}."];
            });
        } catch (ApiException $e) {
            return ['status' => 'manual', 'message' => $e->getMessage()];
        }
    }

    private function profile(Service $service): ?object
    {
        return DB::table('compute_profiles')->where(['plan_id' => $service->plan_id, 'active' => true])
            ->where(fn ($q) => $q->where('location_id', $service->location_id)->orWhereNull('location_id'))
            ->orderByRaw('location_id IS NULL')->orderBy('created_at')->first();
    }

    /** @return array<string, mixed> */
    private function orderConfig(Service $service): array
    {
        $itemId = DB::table('order_item_services')->where('service_id', $service->id)->value('order_item_id');
        $cfg = $itemId ? DB::table('order_items')->where('id', $itemId)->value('config') : null;

        return is_string($cfg) ? (array) json_decode($cfg, true) : [];
    }

    /** @param list<string> $ids */
    private function keys(Server $server, string $organizationId, array $ids): void
    {
        $valid = $ids ? DB::table('compute_ssh_keys')->where('organization_id', $organizationId)->whereIn('id', $ids)->pluck('id')->all() : [];
        DB::table('server_ssh_keys')->where('server_id', $server->id)->delete();
        foreach ($valid as $id) {
            DB::table('server_ssh_keys')->insert(['server_id' => $server->id, 'ssh_key_id' => $id]);
        }
    }
}
