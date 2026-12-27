<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Services;

use App\Core\Exceptions\ApiException;

/** A customer-supplied migration source is contacted by the mail platform's servers: it must be a public host, never an address inside our or the platform's network. */
final class MailHostGuard
{
    public static function assertPublic(string $host): void
    {
        $h = strtolower(trim($host));
        if ($h === '' || strlen($h) > 253 || ! preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $h) || ! str_contains($h, '.') && ! filter_var($h, FILTER_VALIDATE_IP)) {
            throw ApiException::make('validation.failed', 'Enter the IMAP server’s host name, such as imap.example.com.', 422, ['errors' => ['host' => ['Enter the IMAP server’s host name, such as imap.example.com.']]]);
        }
        if ((bool) config('nelsis.compute.allow_private_hosts')) {
            return;
        }
        $ips = filter_var($h, FILTER_VALIDATE_IP) ? [$h] : (gethostbynamel($h) ?: []);
        foreach (@dns_get_record($h, DNS_AAAA) ?: [] as $r) {
            $ips[] = $r['ipv6'] ?? null;
        }
        $ips = array_filter($ips);
        if ($ips === []) {
            throw ApiException::make('validation.failed', "We could not find the server {$h}. Check the name.", 422, ['errors' => ['host' => ["We could not find the server {$h}."]]]);
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw ApiException::make('validation.failed', 'The migration source must be a server on the public internet.', 422, ['errors' => ['host' => ['The migration source must be on the public internet.']]]);
            }
        }
    }
}
