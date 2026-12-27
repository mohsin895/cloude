<?php

declare(strict_types=1);

namespace App\Modules\Companies\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Companies\Models\OrganizationMember;
use App\Modules\Companies\Services\OrganizationAccess;
use App\Modules\Companies\Services\OrganizationContext;
use App\Modules\Companies\Services\OrganizationService;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\MfaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

final class MemberController
{
    public function __construct(private readonly OrganizationService $organizations, private readonly TimePresenter $time) {}

    public function index(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('members.view');

        return ApiResponse::ok($ctx->organization->members()->with(['user', 'role'])->get()
            ->sortBy(fn (OrganizationMember $m) => [array_search($m->role?->slug, ['owner', 'admin', 'billing', 'technical'], true), $m->user->name])
            ->map(fn (OrganizationMember $m) => [
                'id' => $m->id, 'user_id' => $m->user_id, 'name' => $m->user->name, 'email' => $m->user->email,
                'role' => $m->role?->slug, 'mfa_enabled' => $m->user->hasMfaEnabled(), 'you' => $m->user_id === $request->user()->id,
                'can_manage' => $ctx->can('members.manage') && $m->user_id !== $request->user()->id && OrganizationAccess::canManageRole($ctx->role, (string) $m->role?->slug),
                'joined_at' => $this->time->iso($m->created_at),
            ])->values());
    }

    public function update(Request $request, string $organization, string $member): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('members.manage');
        $data = $request->validate(['role' => ['required', Rule::in(OrganizationAccess::ASSIGNABLE)]]);
        $this->organizations->changeRole($ctx, $this->member($ctx, $member), $data['role']);

        return ApiResponse::ok(['role' => $data['role']]);
    }

    public function destroy(Request $request, string $organization, string $member): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('members.manage');
        $this->organizations->remove($ctx, $this->member($ctx, $member));

        return ApiResponse::noContent();
    }

    public function leave(Request $request): JsonResponse
    {
        $this->organizations->leave(OrganizationContext::of($request));

        return ApiResponse::noContent();
    }

    /** Owner only, with re-authentication (password, or a TOTP code for accounts without a password). */
    public function transferOwnership(Request $request, MfaService $mfa): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('ownership.transfer');
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'member_id' => ['required', 'string', 'size:26'],
            'password' => [$user->has_password ? 'required' : 'nullable', 'string'],
            'code' => [! $user->has_password ? 'required' : 'nullable', 'string', 'max:10'],
        ]);
        $ok = $user->has_password
            ? Hash::check((string) $data['password'], $user->password)
            : ($user->hasMfaEnabled() && $mfa->verify($user, (string) $user->mfa_secret, (string) $data['code']));
        if (! $ok) {
            throw ApiException::make('auth.reauth_failed', $user->has_password ? 'Your password is incorrect.' : 'Set a password or enable two-factor authentication to confirm this change.', 422);
        }
        $this->organizations->transferOwnership($ctx, $this->member($ctx, $data['member_id']));

        return ApiResponse::ok(['transferred' => true]);
    }

    private function member(OrganizationContext $ctx, string $id): OrganizationMember
    {
        return OrganizationMember::query()->with(['role', 'user'])->where('organization_id', $ctx->organization->id)->whereKey($id)->first()
            ?? throw ApiException::make('organization.member_not_found', 'Member not found.', 404);
    }
}
