<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Panels;

use App\Modules\Hosting\Models\HostingServer;

/** The adapter for a server's panel. Tests swap in fakes with PanelFactory::fake(). */
final class PanelFactory
{
    /** @var (callable(HostingServer): PanelAdapter)|null */
    private static $override = null;

    public static function for(HostingServer $server): PanelAdapter
    {
        if (self::$override) {
            return (self::$override)($server);
        }

        return match ($server->panel) {
            'cpanel' => new CpanelAdapter($server),
            'plesk' => new PleskAdapter($server),
            'directadmin' => new DirectAdminAdapter($server),
            default => throw PanelException::config("Unknown panel {$server->panel}."),
        };
    }

    /** @param (callable(HostingServer): PanelAdapter)|null $factory */
    public static function fake(?callable $factory): void
    {
        self::$override = $factory;
    }

    /** @return array<string, array<string, bool>> */
    public static function matrix(): array
    {
        $s = new HostingServer(['panel' => 'cpanel', 'hostname' => 'x', 'port' => 1, 'username' => 'x']);
        $out = [];
        foreach (['cpanel' => CpanelAdapter::class, 'plesk' => PleskAdapter::class, 'directadmin' => DirectAdminAdapter::class] as $panel => $class) {
            $out[$panel] = (new $class($s))->capabilities();
        }

        return $out;
    }
}
