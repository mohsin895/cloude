<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Services;

use App\Core\Exceptions\ApiException;

/**
 * Server-side request forgery guard for every URL a customer or staff member can make the platform call (webhook targets,
 * provider base URLs). Production requires https and a public address; the host is resolved once and the request is pinned
 * to the checked address, so DNS cannot change between the check and the call.
 */
final class UrlGuard
{
    /** @return array{host:string, port:int, ip:string, url:string} */
    public static function check(string $url): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $insecureOk = (bool) config('nelsis.integrations.allow_insecure_targets', false);
        if ($host === '' || ! in_array($scheme, $insecureOk ? ['https', 'http'] : ['https'], true) || isset($parts['user']) || isset($parts['pass'])) {
            throw ApiException::make('integration.url_invalid', $insecureOk ? 'Use a full http(s) URL without credentials in it.' : 'Use a full https URL without credentials in it.', 422);
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($port < 1 || $port > 65535 || (! $insecureOk && ! in_array($port, [443, 8443, 8080, 8000, 9443], true))) {
            throw ApiException::make('integration.url_port', 'That port is not allowed.', 422);
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : array_values(array_unique(array_merge(
            array_column(@dns_get_record($host, DNS_A) ?: [], 'ip'),
            array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
        )));
        if ($ips === []) {
            throw ApiException::make('integration.url_unresolvable', 'That host name does not resolve.', 422);
        }
        foreach ($ips as $ip) {
            if (! $insecureOk && ! self::isPublic($ip)) {
                throw ApiException::make('integration.url_private', 'That address is not a public internet address.', 422);
            }
        }

        return ['host' => $host, 'port' => $port, 'ip' => $ips[0], 'url' => $url];
    }

    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        // 100.64.0.0/10 (carrier NAT), 169.254.0.0/16 incl. cloud metadata, IPv6 loopback/unique-local/link-local, IPv4-mapped
        $lower = strtolower($ip);
        if (str_contains($lower, ':')) {
            return ! (str_starts_with($lower, '::1') || str_starts_with($lower, 'fc') || str_starts_with($lower, 'fd') || str_starts_with($lower, 'fe8') || str_starts_with($lower, 'fe9')
                || str_starts_with($lower, 'fea') || str_starts_with($lower, 'feb') || str_starts_with($lower, '::ffff:') || $lower === '::');
        }
        $long = ip2long($ip);

        return $long !== false && ! (($long >= ip2long('100.64.0.0') && $long <= ip2long('100.127.255.255')) || ($long >> 24) === 0);
    }
}
