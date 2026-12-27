<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Services;

/**
 * A DNS resolver that reads a JSON file instead of the internet, for the end-to-end suite only (EMAIL_DNS_FIXTURE). It is never
 * used in production: the container binding refuses it there. A name that is not in the file answers "nothing there" ([]), the same
 * as a real resolver would for a missing record.
 *
 * File shape: {"txt": {"name": ["value", ...]}, "mx": {"name": [{"priority": 10, "host": "mx.example"}]}, "cname": {"name": ["target"]}}
 */
final class FileDnsResolver implements DnsResolver
{
    public function __construct(private readonly string $path) {}

    public function txt(string $name): array
    {
        return array_values(array_map('strval', (array) ($this->read()['txt'][strtolower($name)] ?? [])));
    }

    public function mx(string $name): array
    {
        return array_values(array_map(fn ($x) => ['priority' => (int) ($x['priority'] ?? 0), 'host' => strtolower((string) ($x['host'] ?? ''))], (array) ($this->read()['mx'][strtolower($name)] ?? [])));
    }

    public function cname(string $name): array
    {
        return array_values(array_map(fn ($x) => strtolower(rtrim((string) $x, '.')), (array) ($this->read()['cname'][strtolower($name)] ?? [])));
    }

    /** @return array<string, array<string, mixed>> */
    private function read(): array
    {
        $j = is_file($this->path) ? json_decode((string) file_get_contents($this->path), true) : null;

        return is_array($j) ? $j : [];
    }
}
