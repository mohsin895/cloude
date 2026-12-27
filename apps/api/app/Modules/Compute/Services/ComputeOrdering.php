<?php

declare(strict_types=1);

namespace App\Modules\Compute\Services;

use Illuminate\Support\Facades\DB;

/** Checks the server details a customer enters when ordering a plan that has a compute profile. */
final class ComputeOrdering
{
    /**
     * @param  array<string, mixed>  $item
     * @return list<array{code: string, message: string}>
     */
    public function issues(array $item, ?string $organizationId): array
    {
        $profile = DB::table('compute_profiles')->where(['plan_id' => $item['plan_id'] ?? '', 'active' => true])->orderBy('created_at')->first();
        if (! $profile || $profile->kind === 'dedicated') {
            return [];
        }
        $c = (array) (($item['config'] ?? [])['compute'] ?? []);
        $spec = (array) json_decode((string) $profile->spec, true);
        $out = [];
        if ((int) ($item['quantity'] ?? 1) !== 1) {
            $out[] = ['code' => 'compute.quantity', 'message' => 'Order servers one at a time so each gets its own name and keys.'];
        }
        if (! ComputeValidation::hostname((string) ($c['hostname'] ?? ''))) {
            $out[] = ['code' => 'compute.hostname', 'message' => 'Enter a server name of 1–63 letters, digits or hyphens (not starting or ending with a hyphen).'];
        }
        $os = ($c['os_template_id'] ?? '') !== '' ? DB::table('os_templates')->where(['id' => $c['os_template_id'], 'active' => true, 'provider_account_id' => $profile->provider_account_id])->first() : null;
        if (! $os) {
            $out[] = ['code' => 'compute.os', 'message' => 'Choose an operating system.'];
        } else {
            if ($os->min_disk_gb !== null && (int) ($spec['disk_gb'] ?? 0) < (int) $os->min_disk_gb) {
                $out[] = ['code' => 'compute.os_disk', 'message' => 'This operating system needs a larger disk than the plan includes.'];
            }
            if ($profile->kind === 'gpu' && $os->kind === 'base' && DB::table('os_templates')->where(['provider_account_id' => $profile->provider_account_id, 'kind' => 'gpu_driver', 'active' => true])->exists()) {
                $out[] = ['code' => 'compute.os_gpu', 'message' => 'Choose one of the GPU driver images for this plan.'];
            }
            if ($profile->kind !== 'gpu' && $os->kind === 'gpu_driver') {
                $out[] = ['code' => 'compute.os_gpu', 'message' => 'GPU driver images are for GPU plans.'];
            }
        }
        $ids = (array) ($c['ssh_key_ids'] ?? []);
        if ($ids !== []) {
            $ok = $organizationId ? DB::table('compute_ssh_keys')->where('organization_id', $organizationId)->whereIn('id', $ids)->count() : 0;
            if ($ok !== count($ids)) {
                $out[] = ['code' => 'compute.ssh_keys', 'message' => 'One of the chosen SSH keys is not in your account.'];
            }
        }
        if ($profile->kind === 'gpu') {
            $free = DB::table('gpu_devices')->where(['provider_account_id' => $profile->provider_account_id, 'gpu_model_id' => $spec['gpu_model_id'] ?? '', 'status' => 'free'])->count();
            if ($free < max(1, (int) ($spec['gpu_count'] ?? 1))) {
                $out[] = ['code' => 'compute.gpu_capacity', 'message' => 'This GPU configuration is sold out right now.'];
            }
        }

        return $out;
    }
}
