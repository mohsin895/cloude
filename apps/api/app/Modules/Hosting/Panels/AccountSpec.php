<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Panels;

/** What to create on a panel. The password never leaves the operation's encrypted secrets. */
final class AccountSpec
{
    /** @param array<string, int|null> $limits */
    public function __construct(
        public readonly string $username,
        public readonly string $domain,
        public readonly string $email,
        public readonly string $password,
        public readonly string $package,
        public readonly array $limits = [],
        public readonly bool $reseller = false,
        public readonly ?string $owner = null,
        public readonly ?string $ip = null,
    ) {}
}
