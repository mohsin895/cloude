<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Identity\Models\SocialAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\LoginService;
use App\Modules\Identity\Services\SocialLogin;
use App\Modules\Security\Services\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Optional social sign-in. The website starts the flow (gets the provider URL), receives the provider's
 * redirect on its own callback route and posts {code, state} here. MFA still applies.
 */
final class SocialAuthController
{
    public function __construct(private readonly SocialLogin $social, private readonly LoginService $login, private readonly SecurityLog $security, private readonly TimePresenter $time) {}

    public function providers(): JsonResponse
    {
        return ApiResponse::ok($this->social->enabled());
    }

    public function start(string $provider): JsonResponse
    {
        return ApiResponse::ok(['authorization_url' => $this->social->start($provider, 'login')]);
    }

    public function startLink(Request $request, string $provider): JsonResponse
    {
        return ApiResponse::ok(['authorization_url' => $this->social->start($provider, 'link', $request->user())]);
    }

    public function callback(Request $request, string $provider): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:2048'], 'state' => ['required', 'string', 'size:40'], 'remember' => ['sometimes', 'boolean']]);
        $result = $this->social->complete($provider, $data['state']);
        /** @var User $user */
        $user = $result['user'];

        if ($result['intent'] === 'link') {
            $this->security->event('social.linked', $user, $request, 'warning', ['provider' => $provider]);

            return ApiResponse::ok(['linked' => true, 'provider' => $provider]);
        }
        if ($user->status !== 'active') {
            throw ApiException::make('auth.account_inactive', 'This account is not active. Contact support.', 403);
        }
        $method = 'social:'.$provider;
        $remember = (bool) ($data['remember'] ?? false);
        if ($user->hasMfaEnabled() && ! $this->login->trustedDevice($user, $request)) {
            return ApiResponse::ok(['mfa_required' => true, 'challenge_token' => $this->login->issueChallenge('customer', $user, ['remember' => $remember, 'method' => $method]), 'created' => false]);
        }
        if ($result['created']) {
            $this->security->event('customer.registered', $user, $request, context: ['via' => $method]);
        }

        return ApiResponse::ok([
            'mfa_required' => false,
            'created' => $result['created'],
            'auth' => $this->login->finish('customer', $user, $request, AuthController::ABILITIES, $method, $user->hasMfaEnabled(), $remember, notifyNewDevice: ! $result['created']),
        ]);
    }

    public function accounts(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return ApiResponse::ok([
            'has_password' => $user->has_password,
            'available' => $this->social->enabled(),
            'linked' => $user->socialAccounts()->orderBy('provider')->get()->map(fn (SocialAccount $a) => [
                'id' => $a->id, 'provider' => $a->provider, 'email' => $a->email, 'display_name' => $a->display_name,
                'linked_at' => $this->time->iso($a->created_at), 'last_used_at' => $a->last_used_at ? $this->time->iso($a->last_used_at) : null,
            ])->values(),
        ]);
    }

    public function unlink(Request $request, string $account): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $model = $user->socialAccounts()->whereKey($account)->first() ?? throw ApiException::make('social.not_found', 'Linked account not found.', 404);
        $this->social->unlink($user, $model);
        $this->security->event('social.unlinked', $user, $request, 'warning', ['provider' => $model->provider]);

        return ApiResponse::noContent();
    }
}
