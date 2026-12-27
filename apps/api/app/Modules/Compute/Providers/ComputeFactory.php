<?php

declare(strict_types=1);

namespace App\Modules\Compute\Providers;

use App\Modules\Providers\Models\ProviderAccount;

/** The adapter for a provider account. Tests swap in fakes with ComputeFactory::fake(). */
final class ComputeFactory
{
    /** providers.adapter => class */
    public const ADAPTERS = [
        'proxmox' => ProxmoxAdapter::class,
        'hetzner_cloud' => HetznerCloudAdapter::class,
        'hetzner_robot' => HetznerRobotAdapter::class,
        'solusvm' => SolusVmAdapter::class,
        'virtualizor' => VirtualizorAdapter::class,
    ];

    /** @var (callable(ProviderAccount): ComputeAdapter)|null */
    private static $override = null;

    public static function for(ProviderAccount $account): ComputeAdapter
    {
        if (self::$override) {
            return (self::$override)($account);
        }
        $key = (string) $account->provider?->adapter;
        $class = self::ADAPTERS[$key] ?? throw ComputeException::config("No compute adapter named {$key}.");

        return new $class($account);
    }

    /** @param (callable(ProviderAccount): ComputeAdapter)|null $factory */
    public static function fake(?callable $factory): void
    {
        self::$override = $factory;
    }

    public static function supports(string $adapter): bool
    {
        return isset(self::ADAPTERS[$adapter]);
    }

    /** @return array<string, array<string, bool>> adapter => feature => supported */
    public static function matrix(): array
    {
        $a = new ProviderAccount(['label' => 'matrix']);
        $out = [];
        foreach (self::ADAPTERS as $key => $class) {
            $out[$key] = (new $class($a))->capabilities();
        }

        return $out;
    }
}
