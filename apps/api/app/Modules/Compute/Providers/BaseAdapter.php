<?php

declare(strict_types=1);

namespace App\Modules\Compute\Providers;

use App\Modules\Providers\Models\ProviderAccount;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;

/** Shared plumbing. Anything an adapter does not override is "unsupported" and fails as such. */
abstract class BaseAdapter implements ComputeAdapter
{
    public function __construct(protected readonly ProviderAccount $account) {}

    abstract protected function name(): string;

    /** @return array<string, mixed> */
    protected function creds(): array
    {
        return (array) $this->account->credentials;
    }

    protected function cred(string $key): string
    {
        $v = $this->creds()[$key] ?? '';
        if (! is_string($v) || $v === '') {
            throw ComputeException::config("The {$key} for {$this->account->label} is not set.");
        }

        return $v;
    }

    protected function setting(string $key, mixed $default = null): mixed
    {
        return ((array) $this->account->settings)[$key] ?? $default;
    }

    protected function no(string $feature): never
    {
        throw ComputeException::unsupported($this->name(), $feature);
    }

    /** @return array<string, mixed> */
    protected function json(Response $r): array
    {
        $d = $r->json();

        return is_array($d) ? $d : [];
    }

    public function findByName(string $name): ?array
    {
        return null;
    }

    public function reserveRef(): ?string
    {
        return null;
    }

    public function metrics(ServerRef $ref, CarbonImmutable $since): array
    {
        $this->no('Provider metrics');
    }

    public function backups(ServerRef $ref): array
    {
        return [];
    }

    public function console(ServerRef $ref): array
    {
        $this->no('Console access');
    }

    public function registerSshKey(string $name, string $publicKey): string
    {
        $this->no('SSH keys');
    }

    public function images(): array
    {
        $this->no('Image catalogue');
    }

    public function products(): array
    {
        $this->no('Ordering hardware');
    }

    /** Throws unless the provider supports the capability behind an action. */
    protected function need(string $feature, string $label): void
    {
        if (! ($this->capabilities()[$feature] ?? false)) {
            $this->no($label);
        }
    }

    /** First message of a provider's own error body, for the customer-facing failure reason. */
    protected static function firstString(mixed ...$candidates): ?string
    {
        foreach ($candidates as $c) {
            if (is_string($c) && $c !== '') {
                return $c;
            }
        }

        return null;
    }
}
