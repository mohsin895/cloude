<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Identity\Models\AccessToken;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Services\SessionManager;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

final class IdentityServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(AccessToken::class);
        // Absolute expiry is enforced by Sanctum (expires_at); this adds the idle timeout for sessions.
        Sanctum::authenticateAccessTokensUsing(fn ($token, bool $isValid) => $isValid && $token instanceof AccessToken && SessionManager::withinIdleLimit($token));

        // Reset links open the customer portal or the admin console; neither is served by this API.
        ResetPassword::createUrlUsing(function ($user, string $token): string {
            $base = $user instanceof StaffUser ? config('nelsis.admin_url') : config('nelsis.portal_url');

            return rtrim((string) $base, '/').($user instanceof StaffUser ? '/admin' : '').'/reset-password?'.http_build_query(['token' => $token, 'email' => $user->email]);
        });
    }
}
