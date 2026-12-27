<?php

declare(strict_types=1);

namespace App\Modules\Portal\Services;

/** Portal service types, derived from the product (category) slug. */
final class ServiceTypes
{
    public const MAP = [
        'hosting' => ['shared-hosting', 'wordpress-hosting', 'cloud-hosting', 'reseller-hosting', 'business-hosting', 'managed-cloud'],
        'vps' => ['vps'],
        'vds' => ['vds'],
        'gpu' => ['gpu'],
        'dedicated' => ['dedicated'],
        'email' => ['business-email'],
        'domain' => ['domain-registration'],
        'ssl' => ['ssl'],
        'backup' => ['backup'],
        'cdn' => ['cdn'],
        'custom' => ['custom'],
    ];

    /** Types with a server record (power state, IPs, console). */
    public const SERVER_TYPES = ['vps', 'vds', 'gpu', 'dedicated'];

    public static function of(string $productSlug): string
    {
        foreach (self::MAP as $type => $slugs) {
            if (in_array($productSlug, $slugs, true)) {
                return $type;
            }
        }

        return 'other';
    }

    /** @return list<string> */
    public static function slugs(string $type): array
    {
        return self::MAP[$type] ?? [];
    }

    /** @return list<string> */
    public static function all(): array
    {
        return array_keys(self::MAP);
    }
}
