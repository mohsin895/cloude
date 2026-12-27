<?php

declare(strict_types=1);

namespace App\Modules\Companies\Http\Controllers;

use App\Core\Http\ApiResponse;
use App\Modules\Companies\Models\OrganizationDomain;
use App\Modules\Companies\Models\OrganizationSsoConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * SSO discovery (architecture hook). Given an email, says whether its domain belongs to an organisation
 * with an active SSO connection. No protocol adapter exists yet, so no connection can be active and the
 * answer is always "password sign-in" until one is implemented — this endpoint never pretends otherwise.
 */
final class SsoDiscoveryController
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:320']]);
        $domain = Str::lower(Str::after($data['email'], '@'));
        $orgId = OrganizationDomain::query()->where('domain', $domain)->whereNotNull('verified_at')->value('organization_id');
        $connection = $orgId ? OrganizationSsoConnection::query()->where(['organization_id' => $orgId, 'status' => 'active'])->first() : null;

        return ApiResponse::ok([
            'sso' => $connection !== null,
            'enforced' => (bool) $connection?->enforced,
            'protocol' => $connection?->protocol,
            'methods' => $connection?->enforced ? ['sso'] : array_values(array_filter(['password', $connection ? 'sso' : null])),
        ]);
    }
}
