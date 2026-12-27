<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Models\User;

/**
 * Host-independent email verification links. The email points at the customer portal, which posts the
 * four parameters to POST /api/v1/auth/email/verify. The HMAC binds user id, current email and expiry.
 */
final class EmailVerificationLink
{
    /** @return array{id:string, hash:string, expires:int, signature:string} */
    public static function parameters(User $user, int $minutes = 1440): array
    {
        $expires = now()->addMinutes($minutes)->getTimestamp();
        $hash = sha1(mb_strtolower($user->email));

        return ['id' => $user->id, 'hash' => $hash, 'expires' => $expires, 'signature' => self::sign($user->id, $hash, $expires)];
    }

    public static function url(User $user): string
    {
        return rtrim((string) config('nelsis.portal_url'), '/').'/verify-email?'.http_build_query(self::parameters($user));
    }

    public static function valid(User $user, string $hash, int $expires, string $signature): bool
    {
        return $expires >= time()
            && hash_equals(sha1(mb_strtolower($user->email)), $hash)
            && hash_equals(self::sign($user->id, $hash, $expires), $signature);
    }

    private static function sign(string $id, string $hash, int $expires): string
    {
        return hash_hmac('sha256', "email-verify|{$id}|{$hash}|{$expires}", (string) config('app.key'));
    }
}
