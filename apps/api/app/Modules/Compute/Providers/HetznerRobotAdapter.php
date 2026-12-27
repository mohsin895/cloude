<?php

declare(strict_types=1);

namespace App\Modules\Compute\Providers;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;

/**
 * Hetzner Robot web service for dedicated servers (https://robot-ws.your-server.de), HTTP Basic auth,
 * form-encoded bodies. Endpoints were confirmed against Hetzner's Robot documentation.
 *
 * Offered: reset (software = reboot, hardware = hard reboot), Wake-on-LAN start (only when the server
 * reports wol), rescue system, Linux install, reverse DNS, traffic, terminate (cancellation) and, for
 * staff only, hardware ordering. Not offered: stop, firewall, snapshots, backups, resize, console,
 * metrics and GPU. Robot does not report a power state, so a reset is confirmed by the server
 * answering "ready" afterwards, never by power.
 *
 * Robot limits requests per interval and answers 403 RATE_LIMIT_EXCEEDED; three failed logins block
 * the caller's IP for ten minutes, so a 401 stops all further calls.
 */
final class HetznerRobotAdapter extends BaseAdapter
{
    protected function name(): string
    {
        return 'Hetzner Robot';
    }

    public function capabilities(): array
    {
        return array_merge(array_fill_keys(self::FEATURES, false), [
            'start' => true, 'reboot' => true, 'hard_reboot' => true, 'reinstall' => true, 'rescue' => true, 'rdns' => true, 'bandwidth' => true, 'terminate' => true, 'order' => true, 'ipv6' => true,
        ]);
    }

    private function http(): ProviderHttp
    {
        return new ProviderHttp($this->account, 'https://robot-ws.your-server.de', function (Response $r): ?int {
            if ($r->status() === 403 && ($r->json('error.code') === 'RATE_LIMIT_EXCEEDED')) {
                return max(1, (int) ($r->json('error.interval') ?? 60));
            }

            return null;
        });
    }

    /** @param array<string, mixed> $query @param array<string, mixed>|null $form */
    private function call(string $method, string $path, array $query = [], ?array $form = null, bool $allow404 = false): Response
    {
        $r = $this->http()->request($method, $path, $query, null, $form, ['Accept' => 'application/json'], [$this->cred('username'), $this->cred('password')]);
        if ($r->status() === 404 && $allow404) {
            return $r;
        }
        if ($r->status() >= 400) {
            $code = (string) ($r->json('error.code') ?? '');
            $msg = (string) ($r->json('error.message') ?? 'The request was refused.');
            if (in_array($code, ['RESET_MANUAL_ACTIVE', 'SERVER_LOCKED', 'CONFLICT'], true) || $r->status() === 409) {
                throw ComputeException::transient($msg, $r->status());
            }
            throw ComputeException::permanent($msg, $r->status());
        }

        return $r;
    }

    public function verify(): array
    {
        $r = $this->call('GET', '/server');

        return ['version' => 'Robot', 'detail' => count((array) $r->json()).' dedicated server(s) on this account'];
    }

    public function info(ServerRef $ref): ?array
    {
        $r = $this->call('GET', '/server/'.rawurlencode($ref->ref), [], null, true);
        if ($r->status() === 404) {
            return null;
        }
        $s = (array) $r->json('server');
        $v6 = (string) ($s['server_ipv6_net'] ?? '');
        $in = $out = null;
        try {
            $t = $this->call('POST', '/traffic', [], ['ip' => [(string) ($s['server_ip'] ?? '')], 'from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString(), 'type' => 'month'], true);
            $rows = $t->status() < 400 ? (array) $t->json('traffic.data') : [];
            $d = (array) (reset($rows) ?: []);
            $in = isset($d['in']) ? (int) round(((float) $d['in']) * 1_000_000_000) : null;
            $out = isset($d['out']) ? (int) round(((float) $d['out']) * 1_000_000_000) : null;
        } catch (ComputeException) {
            // Traffic is informational; the status read stays valid without it.
        }

        return ['power' => 'unknown', 'state' => (string) ($s['status'] ?? 'unknown'), 'suspended' => null, 'rescue' => isset($s['rescue']) ? (bool) $s['rescue'] : null, 'locked' => ($s['status'] ?? 'ready') !== 'ready',
            'ipv4' => array_values(array_filter([(string) ($s['server_ip'] ?? '')])), 'ipv6' => $v6 !== '' ? [preg_replace('#/\d+$#', '1', $v6) ?? $v6] : [],
            'vcpu' => null, 'ram_mb' => null, 'disk_gb' => null, 'node' => null, 'name' => $s['server_name'] ?? null, 'traffic_in_bytes' => $in, 'traffic_out_bytes' => $out,
            'wol' => (bool) ($s['wol'] ?? false)];
    }

    public function task(ServerRef $ref, string $task): array
    {
        $i = $this->info($ref);

        return ['state' => ($i['state'] ?? '') === 'ready' ? 'success' : 'running'];
    }

    public function plan(string $action, StepContext $c): array
    {
        return match ($action) {
            'start' => ['wol'], 'reboot' => ['reset_sw'], 'hard_reboot' => ['reset_hw'],
            'rescue_on' => ['rescue_enable', 'reset_hw'], 'rescue_off' => ['rescue_disable', 'reset_hw'],
            'reinstall' => ['linux_install', 'reset_hw'], 'rdns' => ['rdns'], 'terminate' => ['cancel'],
            default => $this->no(str_replace('_', ' ', $action)),
        };
    }

    public function step(string $step, StepContext $c): StepResult
    {
        $n = rawurlencode($c->ref->ref);
        $p = $c->params;
        $mark = fn (): StepResult => StepResult::task('ready');

        switch ($step) {
            case 'wol':
                if (! ($c->info['wol'] ?? false)) {
                    $this->no('Starting this server (Wake-on-LAN is not enabled for it)');
                }
                $this->call('POST', "/wol/{$n}");

                return $mark();
            case 'reset_sw':
                $this->call('POST', "/reset/{$n}", [], ['type' => 'sw']);

                return $mark();
            case 'reset_hw':
                $this->call('POST', "/reset/{$n}", [], ['type' => 'hw']);

                return $mark();
            case 'rescue_enable':
                $r = $this->call('POST', "/boot/{$n}/rescue", [], ['os' => 'linux']);

                return new StepResult(null, [], (string) ($r->json('rescue.password') ?? '') ?: null);
            case 'rescue_disable':
                $this->call('DELETE', "/boot/{$n}/rescue", [], null, true);

                return StepResult::done();
            case 'linux_install':
                $dist = (string) ($p['image'] ?? throw ComputeException::permanent('No distribution chosen.'));
                $r = $this->call('POST', "/boot/{$n}/linux", [], ['dist' => $dist, 'lang' => 'en']);

                return new StepResult(null, [], (string) ($r->json('linux.password') ?? '') ?: null);
            case 'rdns':
                $ip = rawurlencode((string) $p['ip']);
                $ptr = (string) ($p['ptr'] ?? '');
                if ($ptr === '') {
                    $this->call('DELETE', "/rdns/{$ip}", [], null, true);
                } else {
                    $this->call('POST', "/rdns/{$ip}", [], ['ptr' => $ptr]);
                }

                return StepResult::done();
            case 'cancel':
                $this->call('POST', "/server/{$n}/cancellation", [], ['cancellation_date' => (string) ($p['cancellation_date'] ?? 'now'), 'cancellation_reason' => 'Cancelled by Nelsis Cloud']);

                return StepResult::done();
        }

        throw ComputeException::config("Unknown step {$step}.");
    }

    public function products(): array
    {
        return array_values(array_map(fn ($row) => (array) ($row['product'] ?? $row), (array) $this->call('GET', '/order/server/product')->json()));
    }

    /**
     * Staff-only: orders a dedicated server. A test order (test=true) validates the request and orders nothing.
     *
     * @param  array<string, mixed>  $order
     * @return array{id: ?string, status: ?string, test: bool}
     */
    public function order(array $order, bool $test): array
    {
        $form = array_filter(['product_id' => $order['product_id'], 'location' => $order['location'] ?? null, 'dist' => $order['dist'] ?? null, 'lang' => $order['lang'] ?? 'en',
            'comment' => $order['comment'] ?? null, 'test' => $test ? 'true' : null], fn ($v) => $v !== null);
        $r = $this->call('POST', '/order/server/transaction', [], $form);

        return ['id' => $r->json('transaction.id'), 'status' => $r->json('transaction.status'), 'test' => $test];
    }

    public function metrics(ServerRef $ref, CarbonImmutable $since): array
    {
        $this->no('Resource metrics (Robot reports traffic only)');
    }
}
