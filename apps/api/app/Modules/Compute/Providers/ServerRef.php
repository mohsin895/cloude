<?php

declare(strict_types=1);

namespace App\Modules\Compute\Providers;

use App\Modules\Servers\Models\Server;

/** Where a server lives at its provider: the provider's id, the node (Proxmox), its name and primary IP (Robot). */
final class ServerRef
{
    public function __construct(public readonly string $ref, public readonly ?string $node = null, public readonly ?string $name = null, public readonly ?string $ip = null) {}

    public static function of(Server $s): self
    {
        $ip = $s->ipAddresses()->where('version', 4)->orderByDesc('is_primary')->value('address');

        return new self((string) $s->provider_ref, $s->provider_node, $s->hostname, $ip ? (string) $ip : null);
    }
}
