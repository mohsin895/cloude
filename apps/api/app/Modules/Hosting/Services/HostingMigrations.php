<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Hosting\Models\HostingAccount;
use App\Modules\Hosting\Models\HostingMigration;
use App\Modules\Hosting\Models\HostingServer;
use App\Modules\Identity\Models\StaffUser;
use Illuminate\Support\Facades\DB;

/**
 * Moving an account to another server, run by staff:
 *  1. create_target — automated: the account is created on the target server (same username and domain).
 *  2. copy_data     — staff copy files, databases and mail with the panel's own transfer or backup/restore
 *                     tools, then confirm. (Automated data transfer is not built: it depends on panel
 *                     versions and server-to-server access that have not been verified.)
 *  3. switch        — staff confirm DNS points to the new server; the account record moves to it.
 *  4. remove_source — optional, a separately confirmed terminate operation on the old server.
 */
final class HostingMigrations
{
    public function __construct(private readonly HostingOperations $operations) {}

    public function plan(HostingAccount $account, HostingServer $target, StaffUser $staff): HostingMigration
    {
        if (! in_array($account->status, ['active', 'suspended'], true) || ! $account->hosting_server_id) {
            throw ApiException::make('hosting.migration_state', 'Only active or suspended accounts on a panel server can be moved.', 409);
        }
        if ($target->id === $account->hosting_server_id || $target->status !== 'active') {
            throw ApiException::make('hosting.migration_target', 'Choose a different, active server.', 422);
        }
        if ($target->panel !== $account->panel) {
            throw ApiException::make('hosting.migration_panel', 'Moving between different panel types is not supported; pick a '.ucfirst((string) $account->panel).' server.', 422);
        }
        if (HostingAccount::query()->where(['hosting_server_id' => $target->id, 'panel_username' => $account->panel_username])->whereNotIn('status', ['terminated', 'failed'])->exists()) {
            throw ApiException::make('hosting.migration_username', 'The target server already has an account with this username.', 409);
        }

        return DB::transaction(function () use ($account, $target, $staff) {
            $m = HostingMigration::query()->create(['hosting_account_id' => $account->id, 'from_server_id' => $account->hosting_server_id, 'to_server_id' => $target->id,
                'status' => 'creating_target', 'requested_by' => $staff->id, 'steps' => [
                    ['key' => 'create_target', 'label' => 'Create the account on the new server', 'status' => 'running', 'at' => null, 'note' => null],
                    ['key' => 'copy_data', 'label' => 'Copy files, databases and email (panel transfer tools)', 'status' => 'pending', 'at' => null, 'note' => null],
                    ['key' => 'switch', 'label' => 'Point DNS to the new server and switch the account', 'status' => 'pending', 'at' => null, 'note' => null],
                    ['key' => 'remove_source', 'label' => 'Remove the account from the old server (optional)', 'status' => 'pending', 'at' => null, 'note' => null],
                ]]);
            $package = DB::table('hosting_packages')->where('id', $account->hosting_package_id)->first();
            $this->operations->enqueue($target, null, 'migrate_create', [
                'migration_id' => $m->id, 'username' => $account->panel_username, 'domain' => $account->primary_domain, 'email' => $account->contact_email ?? config('nelsis.hosting.contact_email_fallback'),
                'package' => $account->package_ref ?? ($package->package_name ?? 'default'), 'limits' => $account->limits ?? [], 'reseller' => $account->is_reseller, 'ip' => $target->shared_ip,
            ], ['password' => Passwords::generate()], "migrate:{$m->id}:create", $staff);

            return $m;
        });
    }

    public function confirm(HostingMigration $m, string $step, StaffUser $staff, string $note): HostingMigration
    {
        return DB::transaction(function () use ($m, $step, $staff, $note) {
            $m = HostingMigration::query()->lockForUpdate()->findOrFail($m->id);
            $steps = collect($m->steps)->keyBy('key');
            $ready = match ($step) {
                'copy_data' => ($steps['create_target']['status'] ?? null) === 'done' && ($steps['copy_data']['status'] ?? null) === 'pending',
                'switch' => ($steps['copy_data']['status'] ?? null) === 'done' && ($steps['switch']['status'] ?? null) === 'pending',
                'remove_source' => ($steps['switch']['status'] ?? null) === 'done' && ($steps['remove_source']['status'] ?? null) === 'pending',
                default => false,
            };
            if (! $ready) {
                throw ApiException::make('hosting.migration_step', 'That step is not ready yet.', 409);
            }
            $mark = fn (string $k, string $status) => $steps->put($k, array_merge($steps[$k], ['status' => $status, 'at' => now()->toIso8601String(), 'note' => $note.' — '.$staff->name]));
            $status = $m->status;
            if ($step === 'copy_data') {
                $mark('copy_data', 'done');
                $status = 'switching';
            } elseif ($step === 'switch') {
                $account = HostingAccount::query()->lockForUpdate()->findOrFail($m->hosting_account_id);
                $mark('switch', 'done');
                $account->forceFill(['hosting_server_id' => $m->to_server_id, 'server_ref' => $steps['create_target']['panel_ref'] ?? null, 'panel_confirmed_at' => now(), 'status_message' => null])->save();
                $status = 'completed';
            } else {
                $old = HostingServer::query()->findOrFail($m->from_server_id);
                $account = HostingAccount::query()->findOrFail($m->hosting_account_id);
                $this->operations->enqueue($old, null, 'terminate', ['username' => $account->panel_username, 'domain' => $account->primary_domain, 'migration_id' => $m->id],
                    [], "migrate:{$m->id}:remove", $staff);
                $mark('remove_source', 'queued');
            }
            $m->forceFill(['steps' => $steps->values()->all(), 'status' => $status, 'completed_at' => $status === 'completed' ? now() : null])->save();

            return $m;
        });
    }
}
