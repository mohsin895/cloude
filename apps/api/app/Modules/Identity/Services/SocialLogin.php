<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Customers\Services\CustomerRegistrar;
use App\Modules\Identity\Models\SocialAccount;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Socialite\AbstractUser;
use Laravel\Socialite\Contracts\User as ProviderUser;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Throwable;

/**
 * Optional social sign-in (Google, GitHub) with server-side state.
 *
 * Linking rules (account-takeover protection):
 *  - a known provider identity signs in to the account it is linked to;
 *  - a new identity with a provider-verified email that matches no account creates a new account;
 *  - a new identity whose email matches an existing account is NOT linked automatically — the person
 *    signs in normally and links the provider from their security settings;
 *  - identities without a verified email are refused.
 */
final class SocialLogin
{
    public const PROVIDERS = ['google' => 'Google', 'github' => 'GitHub'];

    public function __construct(private readonly CustomerRegistrar $registrar, private readonly SecurityNotifier $notifier) {}

    /** @return list<array{id:string, name:string}> */
    public function enabled(): array
    {
        $out = [];
        foreach (self::PROVIDERS as $id => $name) {
            if (config("services.{$id}.client_id") && config("services.{$id}.client_secret")) {
                $out[] = ['id' => $id, 'name' => $name];
            }
        }

        return $out;
    }

    public function ensureEnabled(string $provider): void
    {
        if (! in_array($provider, array_column($this->enabled(), 'id'), true)) {
            throw ApiException::make('social.provider_unavailable', 'This sign-in provider is not available.', 404);
        }
    }

    /** @return string the provider's authorisation URL */
    public function start(string $provider, string $intent, ?User $linking = null): string
    {
        $this->ensureEnabled($provider);
        $state = Str::random(40);
        Cache::put('social:state:'.$state, ['provider' => $provider, 'intent' => $intent, 'user_id' => $linking?->id], 600);

        $driver = $this->driver($provider)->stateless()->with(array_filter([
            'state' => $state,
            'prompt' => $provider === 'google' ? 'select_account' : null,
        ]));
        if ($provider === 'github') {
            $driver->scopes(['read:user', 'user:email']);
        }

        return $driver->redirect()->getTargetUrl();
    }

    /**
     * @return array{intent:string, user:User, created:bool, account:SocialAccount}
     */
    public function complete(string $provider, string $state): array
    {
        $this->ensureEnabled($provider);
        $stored = Cache::pull('social:state:'.$state);
        if (! is_array($stored) || $stored['provider'] !== $provider) {
            throw ApiException::make('social.state_invalid', 'The sign-in link expired or was already used. Start again.', 422);
        }
        try {
            /** @var ProviderUser $identity */
            $identity = $this->driver($provider)->stateless()->user();
        } catch (Throwable) {
            throw ApiException::make('social.provider_error', 'The provider did not confirm the sign-in. Try again.', 502);
        }

        $raw = $identity instanceof AbstractUser ? $identity->getRaw() : [];
        $email = $identity->getEmail() ? Str::lower($identity->getEmail()) : null;
        $verified = match ($provider) {
            'google' => (bool) ($raw['email_verified'] ?? $raw['verified_email'] ?? false),
            'github' => $email !== null, // Socialite's GitHub driver only returns the primary, verified address
            default => false,
        };
        $existing = SocialAccount::query()->where(['provider' => $provider, 'provider_user_id' => (string) $identity->getId()])->first();

        if ($stored['intent'] === 'link') {
            $user = User::query()->findOrFail($stored['user_id']);
            if ($existing && $existing->user_id !== $user->id) {
                throw ApiException::make('social.already_linked', 'This '.self::PROVIDERS[$provider].' account is linked to a different NELSIS CLOUD account.', 409);
            }
            if (! $existing && $user->socialAccounts()->where('provider', $provider)->exists()) {
                throw ApiException::make('social.provider_already_linked', 'Another '.self::PROVIDERS[$provider].' account is already linked. Unlink it first.', 409);
            }
            $account = $existing ?? $this->link($user, $provider, $identity, $email, $verified);

            return ['intent' => 'link', 'user' => $user, 'created' => false, 'account' => $account];
        }

        if ($existing) {
            $existing->forceFill(['last_used_at' => now(), 'email' => $email, 'email_verified' => $verified])->save();

            return ['intent' => 'login', 'user' => $existing->user, 'created' => false, 'account' => $existing];
        }
        if (! $email || ! $verified) {
            throw ApiException::make('social.email_unverified', self::PROVIDERS[$provider].' did not share a verified email address. Register with your email instead.', 422);
        }
        if (User::query()->where('email', $email)->exists()) {
            throw ApiException::make('social.account_exists', 'An account with this email already exists. Sign in with your password, then link '.self::PROVIDERS[$provider].' from your security settings.', 409);
        }

        $user = $this->registrar->register([
            'name' => $identity->getName() ?: Str::before($email, '@'),
            'email' => $email,
            'email_verified' => true,
            'source' => 'social:'.$provider,
        ]);
        $account = $this->link($user, $provider, $identity, $email, $verified, notify: false);

        return ['intent' => 'login', 'user' => $user, 'created' => true, 'account' => $account];
    }

    private function driver(string $provider): AbstractProvider
    {
        $driver = Socialite::driver($provider);
        if (! $driver instanceof AbstractProvider) {
            throw new \LogicException("Social provider {$provider} must be an OAuth 2 provider.");
        }

        return $driver;
    }

    public function unlink(User $user, SocialAccount $account): void
    {
        $others = $user->socialAccounts()->whereKeyNot($account->id)->count();
        if (! $user->has_password && $others === 0) {
            throw ApiException::make('social.last_sign_in_method', 'Set a password before removing your only sign-in method.', 409);
        }
        $account->delete();
        $this->notifier->send($user, 'social_unlinked', ['provider' => self::PROVIDERS[$account->provider] ?? $account->provider]);
    }

    private function link(User $user, string $provider, ProviderUser $identity, ?string $email, bool $verified, bool $notify = true): SocialAccount
    {
        $account = SocialAccount::query()->create([
            'user_id' => $user->id, 'provider' => $provider, 'provider_user_id' => (string) $identity->getId(),
            'email' => $email, 'email_verified' => $verified, 'display_name' => $identity->getName() ?? $identity->getNickname(),
            'last_used_at' => now(),
        ]);
        if ($notify) {
            $this->notifier->send($user, 'social_linked', ['provider' => self::PROVIDERS[$provider]]);
        }

        return $account;
    }
}
