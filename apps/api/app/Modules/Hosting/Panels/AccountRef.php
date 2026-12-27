<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Panels;

use App\Modules\Hosting\Models\HostingAccount;

/** The identifiers a panel needs to find an account. */
final class AccountRef
{
    public function __construct(public readonly string $username, public readonly string $domain, public readonly ?string $panelRef = null) {}

    public static function of(HostingAccount $a): self
    {
        return new self($a->panel_username, (string) $a->primary_domain, $a->server_ref);
    }
}
