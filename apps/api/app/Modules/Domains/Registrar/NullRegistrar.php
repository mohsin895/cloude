<?php

declare(strict_types=1);

namespace App\Modules\Domains\Registrar;

/** No registrar connected: availability and transfer eligibility are reported as unknown. */
final class NullRegistrar implements Registrar
{
    public function name(): string
    {
        return 'null';
    }

    public function checkAvailability(array $domains): array
    {
        return array_fill_keys($domains, ['status' => 'unknown', 'premium' => false]);
    }

    public function checkTransfer(string $domain): array
    {
        return ['eligible' => null, 'reasons' => []];
    }
}
