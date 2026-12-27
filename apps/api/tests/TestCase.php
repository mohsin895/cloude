<?php

declare(strict_types=1);

namespace Tests;

use App\Modules\Companies\Models\Organization;
use App\Modules\Companies\Models\OrganizationMember;
use App\Modules\Companies\Services\OrganizationService;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

abstract class TestCase extends BaseTestCase
{
    /** Reference seeders run once after the fresh migration (RefreshDatabase). */
    protected bool $seed = true;

    public const PASSWORD = 'Correct-Horse-9';

    public function customer(array $attributes = []): User
    {
        return User::query()->create($attributes + [
            'name' => 'Test Customer', 'email' => 'customer'.Str::lower(Str::random(8)).'@example.com',
            'password' => self::PASSWORD, 'status' => 'active', 'locale' => 'en',
        ]);
    }

    /** A customer who owns an organisation. @return array{0: User, 1: Organization} */
    public function owner(array $attributes = []): array
    {
        $user = $this->customer($attributes);

        return [$user, app(OrganizationService::class)->create($user, ['name' => 'Org '.Str::random(4)])];
    }

    public function addMember(Organization $org, string $role, array $attributes = []): User
    {
        $user = $this->customer($attributes);
        OrganizationMember::query()->create(['organization_id' => $org->id, 'user_id' => $user->id, 'role_id' => OrganizationService::role($role)->id]);

        return $user;
    }

    public function staff(string $role = 'super-admin', array $attributes = [], bool $mfa = true): StaffUser
    {
        $staff = StaffUser::query()->create($attributes + [
            'name' => 'Test Staff', 'email' => 'staff'.Str::lower(Str::random(8)).'@example.com', 'password' => self::PASSWORD, 'status' => 'active',
        ]);
        $staff->roles()->attach(Role::query()->where(['guard' => 'staff', 'slug' => $role])->value('id'));
        if ($mfa) {
            $staff->forceFill(['mfa_secret' => (new Google2FA)->generateSecretKey(32), 'mfa_enabled_at' => now()])->save();
        }

        return $staff;
    }

    /** Signs in through the real endpoint and returns the bearer token. */
    public function signIn(User $user, array $headers = [], bool $remember = false): string
    {
        return $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => self::PASSWORD, 'remember' => $remember], $headers)
            ->assertOk()->json('data.auth.token');
    }

    /** A full staff session token (password + TOTP). */
    public function staffToken(StaffUser $staff, array $headers = []): string
    {
        $challenge = $this->postJson('/api/v1/staff/auth/login', ['email' => $staff->email, 'password' => self::PASSWORD], $headers)
            ->assertOk()->json('data.challenge_token');

        return $this->postJson('/api/v1/staff/auth/login/mfa', ['challenge_token' => $challenge, 'code' => $this->totp((string) $staff->mfa_secret)], $headers)
            ->assertOk()->json('data.auth.token');
    }

    /** TOTP for the next time step: valid within the ±1 window and never equal to a code already used "now". */
    public function totp(string $secret, int $stepOffset = 1): string
    {
        $g = new Google2FA;

        return $g->oathTotp($secret, $g->getTimestamp() + $stepOffset);
    }

    /** @return array<string, string> */
    public function bearer(string $token, array $extra = []): array
    {
        $this->app['auth']->forgetGuards(); // each call authenticates afresh, as separate HTTP requests would

        return ['Authorization' => 'Bearer '.$token] + $extra;
    }

    /** @return array<string, string> */
    public function device(string $id = 'device-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'): array
    {
        return ['X-Device-Id' => $id];
    }
}
