<?php

declare(strict_types=1);

namespace App\Modules\Compute\Providers;

/**
 * Everything an adapter needs to create a server. `plan` is the provider's own plan/server type/template
 * from the compute profile. `gpu` lists the device mappings reserved for this server.
 */
final class ServerSpec
{
    /**
     * @param  list<string>  $sshKeyRefs  provider references of the registered public keys
     * @param  list<array{ref: string, node: string}>  $gpu
     * @param  array<string, mixed>  $profile  the compute profile spec
     * @param  list<string>  $sshPublicKeys
     */
    public function __construct(
        public readonly string $name,
        public readonly string $plan,
        public readonly ?string $image,
        public readonly ?string $location,
        public readonly int $vcpu,
        public readonly int $ramMb,
        public readonly int $diskGb,
        public readonly array $sshKeyRefs = [],
        public readonly array $gpu = [],
        public readonly array $profile = [],
        public readonly ?string $node = null,
        public readonly ?string $vmid = null,
        public readonly bool $ipv6 = true,
        public readonly ?string $label = null,
        public readonly array $sshPublicKeys = [],
    ) {}
}
