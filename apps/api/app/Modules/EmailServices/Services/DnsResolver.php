<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Services;

/** Real DNS lookups for domain verification. null means "could not be looked up" (timeout, server failure), [] means "no such records". */
interface DnsResolver
{
    /** @return list<string>|null each TXT record as one string (chunks joined) */
    public function txt(string $name): ?array;

    /** @return list<array{priority: int, host: string}>|null */
    public function mx(string $name): ?array;

    /** @return list<string>|null targets, lower case, no trailing dot */
    public function cname(string $name): ?array;
}
