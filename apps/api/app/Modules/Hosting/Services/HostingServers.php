<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Hosting\Models\HostingServer;
use App\Modules\Hosting\Panels\PanelException;
use App\Modules\Hosting\Panels\PanelFactory;
use App\Modules\Hosting\Panels\PanelHttp;

/**
 * Adding and testing panel servers. A server is used for provisioning only after a real, read-only
 * API call succeeded with its stored credentials (the database refuses an untested active server).
 */
final class HostingServers
{
    public const DEFAULT_PORTS = ['cpanel' => 2087, 'plesk' => 8443, 'directadmin' => 2222];

    /** Refuse hosts that resolve to private, loopback or reserved addresses (SSRF), unless allowed for development. */
    public static function assertSafeHost(string $hostname): void
    {
        if ((bool) config('nelsis.hosting.allow_private_hosts')) {
            return;
        }
        $ips = filter_var($hostname, FILTER_VALIDATE_IP) ? [$hostname] : (gethostbynamel($hostname) ?: []);
        $v6 = @dns_get_record($hostname, DNS_AAAA) ?: [];
        foreach ($v6 as $r) {
            if (isset($r['ipv6'])) {
                $ips[] = $r['ipv6'];
            }
        }
        if ($ips === []) {
            throw ApiException::make('hosting.host_unresolved', "{$hostname} does not resolve.", 422, ['errors' => ['hostname' => ["{$hostname} does not resolve."]]]);
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw ApiException::make('hosting.host_private', 'Panel servers must be on a public address.', 422, ['errors' => ['hostname' => ['Panel servers must be on a public address.']]]);
            }
        }
    }

    /** @return array{ok: bool, message: string, info: ?array<string, mixed>} */
    public function test(HostingServer $server): array
    {
        PanelHttp::$operationId = null;
        PanelHttp::$attempt = 0;
        try {
            self::assertSafeHost($server->hostname);
            $info = PanelFactory::for($server)->test();
            $result = ['ok' => true, 'message' => 'Connected: '.ucfirst($server->panel).' '.($info['version'] ?? '').' answered with these credentials.', 'info' => $info];
        } catch (PanelException $e) {
            $result = ['ok' => false, 'message' => $e->getMessage(), 'info' => null];
        } catch (ApiException $e) {
            $result = ['ok' => false, 'message' => $e->getMessage(), 'info' => null];
        }
        $server->forceFill([
            'last_checked_at' => now(), 'last_check_ok' => $result['ok'], 'last_check_message' => $result['message'],
            'panel_info' => $result['info'] ?? $server->panel_info,
            'status' => $result['ok'] ? ($server->status === 'error' ? 'pending_test' : $server->status) : ($server->status === 'active' ? 'error' : $server->status),
        ])->save();

        return $result;
    }
}
