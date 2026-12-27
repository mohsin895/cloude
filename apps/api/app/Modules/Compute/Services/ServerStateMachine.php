<?php

declare(strict_types=1);

namespace App\Modules\Compute\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Servers\Models\Server;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The only place a server's status changes. Every change is checked against the table below, runs under
 * a row lock, and writes an append-only server_events row (who, when, from, to, which operation).
 *
 *   pending → provisioning → active ⇄ rescue
 *   active → reinstalling | resizing | suspended | terminating → (back) | terminated
 *   any working state → failed → provisioning (staff retry) | terminated
 */
final class ServerStateMachine
{
    public const STATES = ['pending', 'provisioning', 'active', 'rescue', 'reinstalling', 'resizing', 'suspended', 'terminating', 'terminated', 'failed'];

    private const TRANSITIONS = [
        'pending' => ['provisioning', 'failed', 'terminated'],
        'provisioning' => ['active', 'failed'],
        'active' => ['rescue', 'reinstalling', 'resizing', 'suspended', 'terminating', 'failed'],
        'rescue' => ['active', 'reinstalling', 'suspended', 'terminating', 'failed'],
        'reinstalling' => ['active', 'failed'],
        'resizing' => ['active', 'rescue', 'failed'],
        'suspended' => ['active', 'terminating', 'failed'],
        'terminating' => ['terminated', 'active', 'suspended', 'rescue', 'failed'],
        'failed' => ['provisioning', 'active', 'terminated'],
        'terminated' => [],
    ];

    public static function can(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    /**
     * @param  array<string, mixed>  $detail
     * @param  array<string, mixed>  $patch  other server columns to write in the same save
     */
    public function transition(Server $server, string $to, ?string $operationId = null, ?Model $actor = null, array $detail = [], ?string $message = null, array $patch = [], ?string $ip = null): Server
    {
        return DB::transaction(function () use ($server, $to, $operationId, $actor, $detail, $message, $patch, $ip) {
            $row = Server::query()->whereKey($server->id)->lockForUpdate()->firstOrFail();
            $from = $row->status;
            if ($from !== $to && ! self::can($from, $to)) {
                throw ApiException::make('invalid_transition', "A server cannot go from {$from} to {$to}.", 409);
            }
            $fill = array_merge($patch, ['status' => $to, 'status_message' => $message]);
            if ($from !== $to) {
                $fill['previous_status'] = $from;
            }
            if ($to === 'terminated') {
                $fill['terminated_at'] = now();
            }
            $row->forceFill($fill)->save();
            $this->event($row, $from === $to ? 'note' : 'status_changed', $from, $to, $operationId, $actor, $detail + ($message ? ['message' => $message] : []), $ip);
            $server->setRawAttributes($row->getAttributes(), true);

            return $server;
        });
    }

    /** @param array<string, mixed> $detail */
    public function event(Server $server, string $type, ?string $from = null, ?string $to = null, ?string $operationId = null, ?Model $actor = null, array $detail = [], ?string $ip = null): void
    {
        DB::table('server_events')->insert([
            'id' => strtolower((string) Str::ulid()), 'server_id' => $server->id, 'type' => $type, 'from_status' => $from, 'to_status' => $to, 'compute_operation_id' => $operationId,
            'actor_type' => $actor?->getMorphClass(), 'actor_id' => $actor?->getKey(), 'ip' => $ip, 'detail' => $detail ? json_encode($detail) : null, 'created_at' => now(),
        ]);
    }
}
