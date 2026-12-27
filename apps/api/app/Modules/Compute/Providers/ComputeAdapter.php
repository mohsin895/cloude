<?php

declare(strict_types=1);

namespace App\Modules\Compute\Providers;

use Carbon\CarbonImmutable;

/**
 * One provider's API. An adapter claims a capability only when its request and response formats were
 * confirmed against the provider's own documentation or source (docs/compute/providers.md says which
 * source for each); everything else is "unsupported" and hidden from customers.
 *
 * A change is an *action* (start, resize, reinstall ...). plan() turns it into steps (resize =
 * stop, change type, start); step() performs one step and returns the provider's task id when the work
 * is asynchronous. The runner waits for each task with task(), then reads the server back with info():
 * nothing is recorded as done on the strength of an HTTP 200 alone.
 */
interface ComputeAdapter
{
    public const FEATURES = ['create', 'start', 'stop', 'force_stop', 'reboot', 'hard_reboot', 'reinstall', 'rescue', 'resize', 'snapshot', 'snapshot_delete', 'snapshot_restore',
        'backup', 'backup_delete', 'backup_restore', 'auto_backup', 'firewall', 'rdns', 'metrics', 'bandwidth', 'console', 'suspend', 'terminate', 'ssh_keys', 'gpu', 'images', 'order', 'ipv6'];

    /** @return array<string, bool> feature => supported */
    public function capabilities(): array;

    /** Read-only call proving the credentials work. @return array{version?: string, detail?: string} */
    public function verify(): array;

    /**
     * @return array{power: 'running'|'stopped'|'unknown', state: string, suspended: ?bool, rescue: ?bool, locked: ?bool, ipv4: list<string>, ipv6: list<string>,
     *     vcpu: ?int, ram_mb: ?int, disk_gb: ?int, node: ?string, name: ?string, traffic_in_bytes?: ?int, traffic_out_bytes?: ?int}|null null when the server does not exist
     */
    public function info(ServerRef $ref): ?array;

    /** @return array{state: 'running'|'success'|'failed', message?: ?string} */
    public function task(ServerRef $ref, string $task): array;

    /** Finds a server created earlier under this name, so a create retried after a timeout never makes a second one. @return array{ref: string, node?: ?string}|null */
    public function findByName(string $name): ?array;

    /** A provider-side id that must be chosen by us before the server exists (Proxmox VM ids). Null when the provider assigns ids. */
    public function reserveRef(): ?string;

    /** @return list<string> step names; an unsupported action throws ComputeException::unsupported */
    public function plan(string $action, StepContext $c): array;

    public function step(string $step, StepContext $c): StepResult;

    /** @return list<array{at: string, interval: int, cpu_pct: ?float, mem_used_mb: ?int, mem_total_mb: ?int, disk_read_bytes: ?int, disk_write_bytes: ?int, net_in_bytes: ?int, net_out_bytes: ?int}> */
    public function metrics(ServerRef $ref, CarbonImmutable $since): array;

    /** Backups the provider keeps by itself (Hetzner's daily backups). @return list<array{ref: string, name: string, size_gb: ?float, created_at: ?string}> */
    public function backups(ServerRef $ref): array;

    /** A short-lived console session. @return array{kind: string, url: string, password?: ?string, expires_in: int} */
    public function console(ServerRef $ref): array;

    /** Registers a public key at the provider; returns the provider's reference for it. */
    public function registerSshKey(string $name, string $publicKey): string;

    /** @return list<array{ref: string, name: string, family: string, version: ?string, min_disk_gb: ?int}> */
    public function images(): array;

    /** Orderable hardware (dedicated providers only). @return list<array<string, mixed>> */
    public function products(): array;
}
