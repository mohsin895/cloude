<?php

declare(strict_types=1);

namespace App\Modules\Domains\Registrar;

use App\Modules\Providers\Models\ProviderAccount;

/** The one place that maps a provider's adapter key to an implementation. Add a registrar here. */
final class RegistrarFactory
{
    /** @var array<string, class-string<RegistrarAdapter>> */
    private const ADAPTERS = ['dnsimple' => DnsimpleAdapter::class];

    /** @var array<string, RegistrarAdapter> test double per account id */
    private static array $overrides = [];

    public static function supports(string $adapter): bool
    {
        return isset(self::ADAPTERS[$adapter]);
    }

    /** @return list<string> */
    public static function adapters(): array
    {
        return array_keys(self::ADAPTERS);
    }

    public static function for(ProviderAccount $account): RegistrarAdapter
    {
        if (isset(self::$overrides[$account->id])) {
            return self::$overrides[$account->id];
        }
        $key = (string) $account->provider?->adapter;
        $class = self::ADAPTERS[$key] ?? throw RegistrarException::config("No registrar integration exists for [{$key}].");

        return new $class($account);
    }

    public static function fake(string $accountId, RegistrarAdapter $adapter): void
    {
        self::$overrides[$accountId] = $adapter;
    }

    public static function flush(): void
    {
        self::$overrides = [];
    }
}
