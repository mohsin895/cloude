<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Services;

/** The server's own resolver. A missing name answers [], a failed lookup answers null, so "not there yet" is never confused with "could not ask". */
final class SystemDnsResolver implements DnsResolver
{
    public function txt(string $name): ?array
    {
        $r = $this->lookup($name, DNS_TXT);

        return $r === null ? null : array_values(array_map(fn ($x) => (string) ($x['txt'] ?? ''), $r));
    }

    public function mx(string $name): ?array
    {
        $r = $this->lookup($name, DNS_MX);

        return $r === null ? null : array_values(array_map(fn ($x) => ['priority' => (int) ($x['pri'] ?? 0), 'host' => strtolower(rtrim((string) ($x['target'] ?? ''), '.'))], $r));
    }

    public function cname(string $name): ?array
    {
        $r = $this->lookup($name, DNS_CNAME);

        return $r === null ? null : array_values(array_map(fn ($x) => strtolower(rtrim((string) ($x['target'] ?? ''), '.')), $r));
    }

    /** @return list<array<string, mixed>>|null */
    private function lookup(string $name, int $type): ?array
    {
        if (! preg_match('/^[a-z0-9_]([a-z0-9_.-]{0,251}[a-z0-9_])?$/i', $name)) {
            return [];
        }
        $r = @dns_get_record($name.'.', $type);

        return $r === false ? null : $r;
    }
}
