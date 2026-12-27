<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Transactional;

use App\Modules\EmailServices\Mailbox\MailException;
use App\Modules\Providers\Models\ProviderAccount;

/** The one place that maps a transactional provider's adapter key to an implementation. Mailbox adapters are NOT here. */
final class TransactionalFactory
{
    /** @var array<string, class-string<TransactionalAdapter>> */
    private const ADAPTERS = ['smtp' => SmtpAdapter::class, 'postmark' => PostmarkAdapter::class];

    /** @var array<string, TransactionalAdapter> */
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

    public static function for(ProviderAccount $account): TransactionalAdapter
    {
        if (isset(self::$overrides[$account->id])) {
            return self::$overrides[$account->id];
        }
        $key = (string) $account->provider?->adapter;
        $class = self::ADAPTERS[$key] ?? throw MailException::config("No transactional email integration exists for [{$key}].");

        return new $class($account);
    }

    public static function fake(string $accountId, TransactionalAdapter $adapter): void
    {
        self::$overrides[$accountId] = $adapter;
    }

    public static function flush(): void
    {
        self::$overrides = [];
        SmtpAdapter::$transportFactory = null;
    }
}
