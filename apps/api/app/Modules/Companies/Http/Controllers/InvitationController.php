<?php

declare(strict_types=1);

namespace App\Modules\Companies\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Companies\Models\OrganizationInvitation;
use App\Modules\Companies\Services\OrganizationContext;
use App\Modules\Companies\Services\OrganizationService;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class InvitationController
{
    public function __construct(private readonly OrganizationService $organizations, private readonly TimePresenter $time) {}

    public function index(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('members.view');
        $roles = Role::query()->where('guard', 'customer')->pluck('slug', 'id');

        return ApiResponse::ok($ctx->organization->invitations()->whereNull('accepted_at')->whereNull('revoked_at')->orderByDesc('created_at')->get()
            ->map(fn (OrganizationInvitation $i) => [
                'id' => $i->id, 'email' => $i->email, 'role' => $roles[$i->role_id] ?? null, 'expired' => $i->expires_at->isPast(),
                'expires_at' => $this->time->iso($i->expires_at), 'send_count' => $i->send_count,
                'last_sent_at' => $i->last_sent_at ? $this->time->iso($i->last_sent_at) : null,
            ])->values());
    }

    public function store(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('members.manage');
        $data = $request->validate(['email' => ['required', 'email:rfc', 'max:320'], 'role' => ['required', 'string']]);
        $result = $this->organizations->invite($ctx, $request->user(), $data['email'], $data['role']);
        $i = $result['invitation'];

        return ApiResponse::created(['id' => $i->id, 'email' => $i->email, 'role' => $data['role'], 'expires_at' => $this->time->iso($i->expires_at)]);
    }

    public function resend(Request $request, string $organization, string $invitation): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('members.manage');
        $this->organizations->resend($ctx, $this->find($ctx, $invitation), $request->user());

        return ApiResponse::ok(['sent' => true]);
    }

    public function destroy(Request $request, string $organization, string $invitation): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('members.manage');
        $i = $this->find($ctx, $invitation);
        if (! $i->accepted_at) {
            $i->forceFill(['revoked_at' => now()])->save();
        }

        return ApiResponse::noContent();
    }

    /** Public preview for the invitation page. Reveals only what the invitee needs; the email is masked. */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'size:48']]);
        $i = $this->organizations->findOpenByToken($data['token']);
        if (! $i) {
            throw ApiException::make('organization.invitation_not_found', 'This invitation link is not valid.', 404);
        }
        $state = match (true) {
            $i->accepted_at !== null => 'accepted',
            $i->revoked_at !== null => 'revoked',
            $i->expires_at->isPast() => 'expired',
            default => 'open',
        };
        [$local, $domain] = explode('@', $i->email, 2);

        return ApiResponse::ok([
            'state' => $state,
            'organization' => $i->organization->name,
            'invited_by' => User::query()->whereKey($i->invited_by)->value('name'),
            'role' => Role::query()->whereKey($i->role_id)->value('slug'),
            'email_hint' => Str::substr($local, 0, 1).str_repeat('•', max(1, Str::length($local) - 1)).'@'.$domain,
            'account_exists' => $state === 'open' && User::query()->where('email', $i->email)->exists(),
            'expires_at' => $this->time->iso($i->expires_at),
        ]);
    }

    public function accept(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'size:48']]);
        $i = $this->organizations->findOpenByToken($data['token']) ?? throw ApiException::make('organization.invitation_not_found', 'This invitation link is not valid.', 404);
        $member = $this->organizations->accept($i, $request->user());

        return ApiResponse::ok(['organization_id' => $member->organization_id, 'member_id' => $member->id]);
    }

    private function find(OrganizationContext $ctx, string $id): OrganizationInvitation
    {
        return OrganizationInvitation::query()->where('organization_id', $ctx->organization->id)->whereKey($id)->first()
            ?? throw ApiException::make('organization.invitation_not_found', 'Invitation not found.', 404);
    }
}
