<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Transactional;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Addresses the platform must not email again: hard bounces and spam complaints reported by a provider, or added by staff. */
final class SuppressionList
{
    public static function has(string $address): bool
    {
        return DB::table('mail_suppressions')->where('address', strtolower(trim($address)))->exists();
    }

    public static function add(string $address, string $reason, ?string $accountId, ?string $detail): void
    {
        DB::table('mail_suppressions')->insertOrIgnore(['id' => strtolower((string) Str::ulid()), 'address' => strtolower(trim($address)), 'reason' => $reason, 'provider_account_id' => $accountId,
            'detail' => $detail ? Str::limit($detail, 300, '') : null, 'created_at' => now(), 'updated_at' => now()]);
    }
}
