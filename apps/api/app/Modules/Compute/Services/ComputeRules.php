<?php

declare(strict_types=1);

namespace App\Modules\Compute\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Servers\Models\Server;
use Illuminate\Database\Eloquent\Model;

/**
 * What may be done to a server, and by whom. Customers can only ask for the actions listed under
 * CUSTOMER; there is no action that runs a command on a host, and no endpoint accepts one.
 */
final class ComputeRules
{
    /** action => provider capability it needs */
    public const FEATURE = [
        'create' => 'create', 'start' => 'start', 'stop' => 'stop', 'force_stop' => 'force_stop', 'reboot' => 'reboot', 'hard_reboot' => 'hard_reboot', 'reinstall' => 'reinstall',
        'rescue_on' => 'rescue', 'rescue_off' => 'rescue', 'resize' => 'resize', 'snapshot_create' => 'snapshot', 'snapshot_delete' => 'snapshot_delete', 'snapshot_restore' => 'snapshot_restore',
        'backup_create' => 'backup', 'backup_delete' => 'backup_delete', 'backup_restore' => 'backup_restore', 'auto_backup_on' => 'auto_backup', 'auto_backup_off' => 'auto_backup',
        'firewall' => 'firewall', 'rdns' => 'rdns', 'suspend' => 'suspend', 'unsuspend' => 'suspend', 'terminate' => 'terminate', 'gpu_attach' => 'gpu', 'gpu_detach' => 'gpu',
    ];

    /** Statuses a server must be in for each action. Suspended servers cannot be started by their owner. */
    private const STATUS = [
        'create' => ['pending', 'provisioning', 'failed'], 'start' => ['active', 'rescue'], 'stop' => ['active', 'rescue'], 'force_stop' => ['active', 'rescue'],
        'reboot' => ['active', 'rescue'], 'hard_reboot' => ['active', 'rescue'], 'reinstall' => ['active', 'rescue'], 'rescue_on' => ['active'], 'rescue_off' => ['rescue'],
        'resize' => ['active'], 'snapshot_create' => ['active', 'rescue'], 'snapshot_delete' => ['active', 'rescue', 'suspended'], 'snapshot_restore' => ['active', 'rescue'],
        'backup_create' => ['active', 'rescue'], 'backup_delete' => ['active', 'rescue', 'suspended'], 'backup_restore' => ['active', 'rescue'],
        'auto_backup_on' => ['active', 'rescue'], 'auto_backup_off' => ['active', 'rescue'], 'firewall' => ['active', 'rescue'], 'rdns' => ['active', 'rescue'],
        'suspend' => ['active', 'rescue'], 'unsuspend' => ['suspended'], 'terminate' => ['active', 'rescue', 'suspended', 'failed'], 'gpu_attach' => ['active'], 'gpu_detach' => ['active'],
    ];

    /** What the customer's own account can ask for. Termination, resize and suspension are not here: they follow billing and staff confirmation. */
    public const CUSTOMER = ['start', 'stop', 'force_stop', 'reboot', 'hard_reboot', 'reinstall', 'rescue_on', 'rescue_off', 'snapshot_create', 'snapshot_delete', 'snapshot_restore',
        'backup_create', 'backup_delete', 'backup_restore', 'auto_backup_on', 'auto_backup_off', 'firewall', 'rdns'];

    /** Data-destroying actions: need a human actor and the server's hostname typed back. */
    public const DESTRUCTIVE = ['reinstall', 'terminate', 'snapshot_restore', 'backup_restore'];

    /** The status a server shows while the action is in progress. */
    public const WORKING = ['create' => 'provisioning', 'reinstall' => 'reinstalling', 'resize' => 'resizing', 'terminate' => 'terminating'];

    public static function assertCan(Server $server, string $action): void
    {
        if (! isset(self::STATUS[$action])) {
            throw ApiException::make('unknown_action', "Unknown action {$action}.", 422);
        }
        if (! in_array($server->status, self::STATUS[$action], true)) {
            throw ApiException::make('invalid_state', "This server is {$server->status}, so it cannot {$action}.", 409, ['status' => $server->status]);
        }
    }

    /** Destructive actions are never taken on behalf of an automated actor (AI agents, integrations, the scheduler). */
    public static function assertHumanActor(?Model $actor, string $action): void
    {
        if (in_array($action, self::DESTRUCTIVE, true) && ! in_array($actor?->getMorphClass(), ['users', 'staff_users'], true)) {
            throw ApiException::make('human_required', 'This action must be requested by a signed-in person.', 403);
        }
    }

    public static function assertConfirmed(Server $server, string $action, ?string $typed): void
    {
        if (in_array($action, self::DESTRUCTIVE, true) && ($typed === null || strcasecmp(trim($typed), $server->hostname) !== 0)) {
            throw ApiException::make('confirmation_required', "Type the server's name ({$server->hostname}) to confirm.", 422);
        }
    }
}
