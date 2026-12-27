<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Http\Controllers\Developer;

use App\Core\Exceptions\ApiException;
use App\Modules\Integrations\Services\OAuthService;
use App\Modules\Management\Services\SettingsRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The public OAuth endpoints an application calls. Responses are never cached. */
final class OAuthController
{
    public function __construct(private readonly OAuthService $oauth) {}

    public function token(Request $request): JsonResponse
    {
        $this->enabled();
        $d = $request->validate([
            'grant_type' => ['required', 'in:authorization_code,refresh_token'], 'client_id' => ['required', 'string', 'max:60'], 'client_secret' => ['nullable', 'string', 'max:100'],
            'code' => ['required_if:grant_type,authorization_code', 'string', 'max:200'], 'redirect_uri' => ['required_if:grant_type,authorization_code', 'string', 'max:500'],
            'code_verifier' => ['required_if:grant_type,authorization_code', 'string', 'min:43', 'max:128'], 'refresh_token' => ['required_if:grant_type,refresh_token', 'string', 'max:200'],
        ]);
        $out = $d['grant_type'] === 'authorization_code'
            ? $this->oauth->exchangeCode($d['client_id'], $d['client_secret'] ?? null, $d['code'], $d['redirect_uri'], $d['code_verifier'])
            : $this->oauth->refresh($d['client_id'], $d['client_secret'] ?? null, $d['refresh_token']);

        return response()->json($out)->header('Cache-Control', 'no-store')->header('Pragma', 'no-cache');
    }

    public function revoke(Request $request): JsonResponse
    {
        $this->enabled();
        $d = $request->validate(['token' => ['required', 'string', 'max:200']]);
        $this->oauth->revoke($d['token']);

        return response()->json(new \stdClass)->header('Cache-Control', 'no-store');
    }

    private function enabled(): void
    {
        if (! SettingsRegistry::get('integrations', 'oauth_enabled')) {
            throw ApiException::make('oauth.disabled', 'OAuth is switched off.', 403);
        }
    }
}
