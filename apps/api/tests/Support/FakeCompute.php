<?php

declare(strict_types=1);

use App\Modules\Compute\Providers\BaseAdapter;
use App\Modules\Compute\Providers\ComputeAdapter;
use App\Modules\Compute\Providers\ComputeException;
use App\Modules\Compute\Providers\ServerRef;
use App\Modules\Compute\Providers\StepContext;
use App\Modules\Compute\Providers\StepResult;
use App\Modules\Providers\Models\ProviderAccount;
use Carbon\CarbonImmutable;

/**
 * An in-memory hypervisor/cloud for orchestration tests. Servers exist only after a create step, power is a
 * state, tasks finish after a number of polls, and failures are injected per step name.
 */
final class FakeCompute extends BaseAdapter
{
    /** @var array<string, array<string, mixed>> */
    public array $servers = [];

    /** @var list<string> */
    public array $calls = [];

    /** @var array<string, ComputeException|int> step => exception to throw (int = for the next N calls) */
    public array $fail = [];

    /** @var array<string, int> */
    private array $left = [];

    /** @var array<string, int> */
    private array $polled = [];

    public int $taskPolls = 0;

    public bool $silentCreate = false;   // the create "succeeds" but the server never starts

    public bool $asyncNameLookup = true; // findByName sees servers made earlier

    /** @var array<string, bool> */
    public array $caps = [];

    public int $nextId = 100;

    public function __construct(ProviderAccount $account)
    {
        parent::__construct($account);
        $this->caps = array_merge(array_fill_keys(ComputeAdapter::FEATURES, true), ['order' => false, 'console' => true]);
    }

    protected function name(): string
    {
        return 'FakeCloud';
    }

    public function capabilities(): array
    {
        return $this->caps;
    }

    public function verify(): array
    {
        return ['version' => 'fake', 'detail' => 'ok'];
    }

    public function reserveRef(): ?string
    {
        return null;
    }

    public function findByName(string $name): ?array
    {
        foreach ($this->servers as $ref => $s) {
            if ($s['name'] === $name) {
                return ['ref' => (string) $ref];
            }
        }

        return null;
    }

    public function info(ServerRef $ref): ?array
    {
        $this->calls[] = "info:{$ref->ref}";
        $s = $this->servers[$ref->ref] ?? null;

        return $s ? ['power' => $s['power'], 'state' => $s['power'], 'suspended' => $s['suspended'], 'rescue' => $s['rescue'], 'locked' => false, 'ipv4' => $s['ipv4'], 'ipv6' => [],
            'vcpu' => $s['vcpu'], 'ram_mb' => $s['ram_mb'], 'disk_gb' => $s['disk_gb'], 'node' => null, 'name' => $s['name']] : null;
    }

    public function task(ServerRef $ref, string $task): array
    {
        $this->calls[] = "task:{$task}";
        $this->polled[$task] = ($this->polled[$task] ?? 0) + 1;

        return $this->polled[$task] > $this->taskPolls ? ['state' => 'success'] : ['state' => 'running'];
    }

    public function plan(string $action, StepContext $c): array
    {
        return match ($action) {
            'create' => ['create'], 'start', 'unsuspend' => ['start'], 'stop', 'force_stop', 'suspend' => ['stop'], 'reboot', 'hard_reboot' => ['reboot'], 'reinstall' => ['rebuild'],
            'rescue_on' => ['rescue_on'], 'rescue_off' => ['rescue_off'], 'resize' => ['stop', 'resize', 'start'], 'terminate' => ['delete'],
            'snapshot_create' => ['snapshot'], 'snapshot_delete', 'backup_delete' => ['delete_image'], 'snapshot_restore', 'backup_restore' => ['rebuild'], 'backup_create' => ['snapshot'],
            'firewall', 'rdns', 'auto_backup_on', 'auto_backup_off', 'gpu_attach', 'gpu_detach' => ['noop'],
            default => $this->no($action),
        };
    }

    public function step(string $step, StepContext $c): StepResult
    {
        $this->calls[] = "step:{$step}:{$c->ref->ref}";
        if (isset($this->fail[$step])) {
            $f = $this->fail[$step];
            if ($f instanceof ComputeException) {
                throw $f;
            }
            $this->left[$step] ??= $f;
            if ($this->left[$step] > 0) {
                $this->left[$step]--;
                throw ComputeException::transient('Provider timeout');
            }
        }
        $ref = (string) ($c->state['ref'] ?? $c->ref->ref);
        $t = fn () => StepResult::task('t'.++$this->nextId);
        switch ($step) {
            case 'create':
                $ref = (string) ++$this->nextId;
                $this->servers[$ref] = ['name' => $c->spec->name, 'power' => $this->silentCreate ? 'stopped' : 'running', 'suspended' => false, 'rescue' => false, 'ipv4' => ['203.0.113.'.($this->nextId % 250)],
                    'vcpu' => $c->spec->vcpu, 'ram_mb' => $c->spec->ramMb, 'disk_gb' => $c->spec->diskGb, 'image' => $c->spec->image, 'keys' => $c->spec->sshPublicKeys];

                return StepResult::task('t'.++$this->nextId, ['ref' => $ref], 'Pw-'.bin2hex(random_bytes(6)));
            case 'start':
                $this->servers[$ref]['power'] = 'running';
                $this->servers[$ref]['suspended'] = false;

                return $t();
            case 'stop':
                $this->servers[$ref]['power'] = 'stopped';

                return $t();
            case 'reboot':
                $this->servers[$ref]['power'] = 'running';

                return $t();
            case 'rebuild':
                $this->servers[$ref]['image'] = $c->params['image'] ?? null;
                $this->servers[$ref]['keys'] = $c->params['ssh_public_keys'] ?? [];
                $this->servers[$ref]['power'] = 'running';

                return StepResult::task('t'.++$this->nextId, [], 'Re-'.bin2hex(random_bytes(4)));
            case 'rescue_on':
                $this->servers[$ref]['rescue'] = true;

                return StepResult::task('t'.++$this->nextId, [], 'Rescue-'.bin2hex(random_bytes(4)));
            case 'rescue_off':
                $this->servers[$ref]['rescue'] = false;

                return $t();
            case 'resize':
                $this->servers[$ref]['vcpu'] = $c->params['vcpu'] ?? $this->servers[$ref]['vcpu'];
                $this->servers[$ref]['ram_mb'] = $c->params['ram_mb'] ?? $this->servers[$ref]['ram_mb'];

                return $t();
            case 'delete':
                unset($this->servers[$ref]);

                return $t();
            case 'snapshot':
                return StepResult::task('t'.++$this->nextId, [], null, ['snapshot_ref' => 'img-'.++$this->nextId, 'backup_ref' => 'img-'.$this->nextId]);
            case 'delete_image':
            case 'noop':
                return StepResult::done();
        }

        throw ComputeException::config("Unknown step {$step}.");
    }

    public function metrics(ServerRef $ref, CarbonImmutable $since): array
    {
        return [['at' => now()->subMinutes(2)->toIso8601String(), 'interval' => 60, 'cpu_pct' => 12.5, 'mem_used_mb' => 512, 'mem_total_mb' => 1024, 'disk_read_bytes' => 10, 'disk_write_bytes' => 20, 'net_in_bytes' => 1000, 'net_out_bytes' => 2000]];
    }

    public function console(ServerRef $ref): array
    {
        return ['kind' => 'vnc_websocket', 'url' => 'wss://console.example.test/'.$ref->ref, 'password' => 'one-time', 'expires_in' => 120];
    }

    public function registerSshKey(string $name, string $publicKey): string
    {
        $this->calls[] = "key:{$name}";

        return 'key-'.substr(md5($publicKey), 0, 8);
    }

    public function images(): array
    {
        return [['ref' => 'ubuntu-24.04', 'name' => 'Ubuntu 24.04', 'family' => 'linux', 'version' => '24.04', 'min_disk_gb' => 10]];
    }

    public function backups(ServerRef $ref): array
    {
        return [];
    }

    public function count(string $prefix): int
    {
        return count(array_filter($this->calls, fn ($c) => str_starts_with($c, $prefix)));
    }
}
