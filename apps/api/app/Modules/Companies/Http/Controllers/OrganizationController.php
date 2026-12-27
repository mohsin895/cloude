<?php

declare(strict_types=1);

namespace App\Modules\Companies\Http\Controllers;

use App\Core\Http\ApiResponse;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Companies\Models\Organization;
use App\Modules\Companies\Models\OrganizationMember;
use App\Modules\Companies\Services\OrganizationAccess;
use App\Modules\Companies\Services\OrganizationContext;
use App\Modules\Companies\Services\OrganizationService;
use App\Modules\Identity\Models\AccessToken;
use App\Modules\Identity\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class OrganizationController
{
    public function __construct(private readonly OrganizationService $organizations, private readonly TimePresenter $time) {}

    /** Organisations the caller belongs to (an org-scoped API token sees only its organisation). */
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $token = $user->currentAccessToken();
        $members = OrganizationMember::query()->with(['organization', 'role'])->where('user_id', $user->id)
            ->whereHas('organization', fn ($q) => $q->where('status', '!=', 'closed'))
            ->when($token instanceof AccessToken && $token->organization_id !== null, fn ($q) => $q->where('organization_id', $token instanceof AccessToken ? $token->organization_id : null))
            ->get();

        return ApiResponse::ok($members->map(fn (OrganizationMember $m) => $this->summary($m->organization, (string) $m->role?->slug))->values());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:160'],
            'legal_name' => ['nullable', 'string', 'max:200'],
            'country_code' => ['nullable', 'string', 'size:2', Rule::exists('countries', 'code')],
            'default_currency' => ['nullable', Rule::in(config('nelsis.money.enabled_currencies'))],
            'timezone' => ['nullable', 'timezone:all'],
        ]);
        $org = $this->organizations->create($request->user(), $data);

        return ApiResponse::created($this->summary($org, 'owner'));
    }

    public function show(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('org.view');
        $o = $ctx->organization;

        return ApiResponse::ok($this->summary($o, $ctx->role) + [
            'legal_name' => $o->legal_name, 'tax_id' => $o->tax_id, 'country_code' => $o->country_code, 'timezone' => $o->timezone,
            'kyc_status' => $o->kyc_status, 'owner_id' => $o->owner_id, 'member_count' => $o->members()->count(),
            'permissions' => $ctx->permissions,
            'created_at' => $this->time->iso($o->created_at),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('org.manage');
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:160'],
            'legal_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'tax_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'country_code' => ['sometimes', 'nullable', 'string', 'size:2', Rule::exists('countries', 'code')],
            'timezone' => ['sometimes', 'nullable', 'timezone:all'],
        ]);
        $ctx->organization->update($data);

        return $this->show($request);
    }

    /** Catalogue of organisation roles and what each can do (for the team UI). */
    public function roles(): JsonResponse
    {
        return ApiResponse::ok([
            'permissions' => OrganizationAccess::PERMISSIONS,
            'roles' => collect(['owner', 'admin', 'billing', 'technical'])->map(fn ($r) => [
                'slug' => $r, 'permissions' => OrganizationAccess::forRole($r), 'assignable' => in_array($r, OrganizationAccess::ASSIGNABLE, true),
            ])->values(),
        ]);
    }

    /** @return array<string, mixed> */
    private function summary(Organization $o, string $role): array
    {
        return ['id' => $o->id, 'name' => $o->name, 'slug' => $o->slug, 'status' => $o->status, 'default_currency' => $o->default_currency, 'role' => $role];
    }
}
