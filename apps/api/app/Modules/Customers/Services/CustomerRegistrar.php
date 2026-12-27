<?php

declare(strict_types=1);

namespace App\Modules\Customers\Services;

use App\Modules\Companies\Services\OrganizationService;
use App\Modules\Customers\Models\CustomerProfile;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Creates a customer account with its first organisation (owner) and profile. */
final class CustomerRegistrar
{
    public function __construct(private readonly OrganizationService $organizations) {}

    /**
     * @param array{name:string, email:string, password?:string|null, company?:string|null, country_code?:string|null,
     *              currency?:string|null, timezone?:string|null, marketing_consent?:bool, email_verified?:bool, source?:string} $data
     */
    public function register(array $data): User
    {
        return DB::transaction(function () use ($data) {
            $hasPassword = isset($data['password']) && $data['password'] !== '';
            $user = User::query()->create([
                'name' => $data['name'],
                'email' => Str::lower($data['email']),
                // Social-only accounts get an unusable random password; has_password=false blocks password sign-in.
                'password' => $hasPassword ? $data['password'] : Str::random(64),
                'has_password' => $hasPassword,
                'password_changed_at' => $hasPassword ? now() : null,
                'email_verified_at' => ($data['email_verified'] ?? false) ? now() : null,
                'country_code' => $data['country_code'] ?? null,
                'timezone' => $data['timezone'] ?? null,
                'locale' => 'en',
                'status' => 'active',
            ]);

            $this->organizations->create($user, [
                'name' => $data['company'] ?? $data['name'],
                'country_code' => $data['country_code'] ?? null,
                'default_currency' => $data['currency'] ?? null,
            ]);

            CustomerProfile::query()->create([
                'user_id' => $user->id,
                'marketing_consent' => (bool) ($data['marketing_consent'] ?? false),
                'marketing_consent_at' => ($data['marketing_consent'] ?? false) ? now() : null,
                'signup_source' => $data['source'] ?? 'api',
            ]);

            return $user;
        });
    }
}
