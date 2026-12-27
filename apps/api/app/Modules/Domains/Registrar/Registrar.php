<?php

declare(strict_types=1);

namespace App\Modules\Domains\Registrar;

/**
 * Registrar adapter contract. A concrete adapter is added only once a registrar (or the registry, for
 * .bd) has been contracted and its API documented; see docs/providers.md. Until then the "null" driver
 * is used, which never claims a domain is available or transferable.
 */
interface Registrar
{
    public function name(): string;

    /**
     * @param  list<string>  $domains  normalised FQDNs
     * @return array<string, array{status: 'available'|'taken'|'unknown', premium: bool}>
     */
    public function checkAvailability(array $domains): array;

    /** @return array{eligible: bool|null, reasons: list<string>} null = cannot be determined online */
    public function checkTransfer(string $domain): array;
}
