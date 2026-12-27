<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Mailbox;

use App\Modules\Providers\Models\ProviderAccount;

/** The one place that maps a mailbox provider's adapter key to an implementation. Transactional adapters are NOT here. */
final class MailboxFactory
{
    /** @var array<string, class-string<MailboxProviderAdapter>> */
    private const ADAPTERS = ['mailcow' => MailcowAdapter::class];

    /** @var array<string, MailboxProviderAdapter> */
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

    public static function for(ProviderAccount $account): MailboxProviderAdapter
    {
        if (isset(self::$overrides[$account->id])) {
            return self::$overrides[$account->id];
        }
        $key = (string) $account->provider?->adapter;
        $class = self::ADAPTERS[$key] ?? throw MailException::config("No mailbox hosting integration exists for [{$key}].");

        return new $class($account);
    }

    public static function fake(string $accountId, MailboxProviderAdapter $adapter): void
    {
        self::$overrides[$accountId] = $adapter;
    }

    public static function flush(): void
    {
        self::$overrides = [];
    }
}
