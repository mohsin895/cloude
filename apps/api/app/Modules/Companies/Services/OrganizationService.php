<?php

declare(strict_types=1);

namespace App\Modules\Companies\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Companies\Models\Organization;
use App\Modules\Companies\Models\OrganizationInvitation;
use App\Modules\Companies\Models\OrganizationMember;
use App\Modules\Companies\Notifications\TeamInvitation;
use App\Modules\Identity\Models\AccessToken;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\SecurityNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/** Organisation lifecycle, team membership, invitations and ownership. */
final class OrganizationService
{
    public function __construct(private readonly AuditLogger $audit, private readonly SecurityNotifier $notifier, private readonly TimePresenter $time) {}

    /** @param array{name:string, country_code?:string|null, default_currency?:string|null, timezone?:string|null, legal_name?:string|null} $data */
    public function create(User $owner, array $data): Organization
    {
        return DB::transaction(function () use ($owner, $data) {
            $org = Organization::query()->create([
                'name' => $data['name'],
                'legal_name' => $data['legal_name'] ?? null,
                'slug' => Str::slug(Str::limit($data['name'], 60, '')).'-'.Str::lower(Str::random(6)),
                'country_code' => $data['country_code'] ?? null,
                'timezone' => $data['timezone'] ?? null,
                'default_currency' => $data['default_currency'] ?? config('nelsis.money.default_currency'),
                'credit_limit' => '0',
                'owner_id' => $owner->id,
            ]);
            OrganizationMember::query()->create(['organization_id' => $org->id, 'user_id' => $owner->id, 'role_id' => self::role('owner')->id]);

            return $org;
        });
    }

    public static function role(string $slug): Role
    {
        return Role::query()->where(['guard' => 'customer', 'slug' => $slug])->firstOrFail();
    }

    /** @return array{invitation: OrganizationInvitation, token: string} */
    public function invite(OrganizationContext $ctx, User $inviter, string $email, string $role): array
    {
        $email = Str::lower(trim($email));
        if (! in_array($role, OrganizationAccess::ASSIGNABLE, true) || ! OrganizationAccess::canManageRole($ctx->role, $role)) {
            throw ApiException::make('organization.role_not_allowed', 'You cannot invite someone with this role.', 403);
        }
        $isMember = OrganizationMember::query()->where('organization_id', $ctx->organization->id)
            ->whereHas('user', fn ($q) => $q->where('email', $email))->exists();
        if ($isMember) {
            throw ApiException::make('organization.already_member', 'This person is already a member of the organisation.', 409);
        }
        $open = OrganizationInvitation::query()->where(['organization_id' => $ctx->organization->id, 'email' => $email])
            ->whereNull('accepted_at')->whereNull('revoked_at')->first();
        if ($open && $open->expires_at->isFuture()) {
            throw ApiException::make('organization.invitation_exists', 'An invitation for this email is already open. Resend it instead.', 409);
        }
        $open?->forceFill(['revoked_at' => now()])->save(); // expired: replace it

        $token = Str::random(48);
        $invitation = OrganizationInvitation::query()->create([
            'organization_id' => $ctx->organization->id, 'email' => $email, 'role_id' => self::role($role)->id,
            'token_hash' => hash('sha256', $token), 'expires_at' => now()->addDays((int) config('nelsis.security.invitations.ttl_days')),
            'invited_by' => $inviter->id, 'last_sent_at' => now(), 'send_count' => 1,
        ]);
        $this->sendInvitation($invitation, $ctx->organization, $inviter, $role, $token);
        $this->audit->record('organization.member_invited', $ctx->organization, null, ['email' => $email, 'role' => $role]);

        return ['invitation' => $invitation, 'token' => $token];
    }

    /** Rotates the token (old links stop working) and extends the expiry. */
    public function resend(OrganizationContext $ctx, OrganizationInvitation $invitation, User $actor): void
    {
        if ($invitation->accepted_at || $invitation->revoked_at) {
            throw ApiException::make('organization.invitation_closed', 'This invitation is no longer open.', 409);
        }
        if ($invitation->send_count >= (int) config('nelsis.security.invitations.max_sends')) {
            throw ApiException::make('organization.invitation_resend_limit', 'This invitation was sent too many times. Revoke it and invite again later.', 429);
        }
        $role = (string) Role::query()->whereKey($invitation->role_id)->value('slug');
        if (! OrganizationAccess::canManageRole($ctx->role, $role)) {
            throw ApiException::make('organization.role_not_allowed', 'You cannot manage invitations for this role.', 403);
        }
        $token = Str::random(48);
        $invitation->forceFill([
            'token_hash' => hash('sha256', $token), 'expires_at' => now()->addDays((int) config('nelsis.security.invitations.ttl_days')),
            'last_sent_at' => now(), 'send_count' => $invitation->send_count + 1,
        ])->save();
        $this->sendInvitation($invitation, $ctx->organization, $actor, $role, $token);
    }

    public function findOpenByToken(string $token): ?OrganizationInvitation
    {
        return OrganizationInvitation::query()->where('token_hash', hash('sha256', $token))->first();
    }

    public function accept(OrganizationInvitation $invitation, User $user): OrganizationMember
    {
        if ($invitation->accepted_at || $invitation->revoked_at || $invitation->expires_at->isPast()) {
            throw ApiException::make('organization.invitation_closed', 'This invitation has expired or is no longer valid. Ask for a new one.', 410);
        }
        if (Str::lower($user->email) !== Str::lower($invitation->email)) {
            throw ApiException::make('organization.invitation_email_mismatch', 'This invitation was sent to a different email address. Sign in with that address to accept it.', 403);
        }

        return DB::transaction(function () use ($invitation, $user) {
            $member = OrganizationMember::query()->firstOrCreate(
                ['organization_id' => $invitation->organization_id, 'user_id' => $user->id],
                ['role_id' => $invitation->role_id, 'invited_by' => $invitation->invited_by],
            );
            $invitation->forceFill(['accepted_at' => now(), 'accepted_by' => $user->id])->save();
            // The invitation link reached this inbox, which proves control of the address.
            if (! $user->hasVerifiedEmail()) {
                $user->markEmailAsVerified();
            }
            $this->audit->record('organization.member_joined', $member, null, ['organization_id' => $invitation->organization_id, 'role_id' => $invitation->role_id]);

            return $member;
        });
    }

    public function changeRole(OrganizationContext $ctx, OrganizationMember $member, string $newRole): void
    {
        $current = (string) $member->role?->slug;
        if ($member->user_id === $ctx->membership->user_id) {
            throw ApiException::make('organization.cannot_change_self', 'You cannot change your own role.', 403);
        }
        if ($current === 'owner' || ! in_array($newRole, OrganizationAccess::ASSIGNABLE, true)
            || ! OrganizationAccess::canManageRole($ctx->role, $current) || ! OrganizationAccess::canManageRole($ctx->role, $newRole)) {
            throw ApiException::make('organization.role_not_allowed', 'You cannot make this role change.', 403);
        }
        $member->forceFill(['role_id' => self::role($newRole)->id])->save();
    }

    public function remove(OrganizationContext $ctx, OrganizationMember $member): void
    {
        $role = (string) $member->role?->slug;
        if ($role === 'owner') {
            throw ApiException::make('organization.cannot_remove_owner', 'The owner cannot be removed. Transfer ownership first.', 403);
        }
        if ($member->user_id === $ctx->membership->user_id) {
            throw ApiException::make('organization.use_leave', 'Use “leave organisation” to remove yourself.', 422);
        }
        if (! OrganizationAccess::canManageRole($ctx->role, $role)) {
            throw ApiException::make('organization.role_not_allowed', 'You cannot remove this member.', 403);
        }
        $this->detach($member);
    }

    public function leave(OrganizationContext $ctx): void
    {
        if ($ctx->role === 'owner') {
            throw ApiException::make('organization.owner_cannot_leave', 'Transfer ownership before leaving the organisation.', 403);
        }
        $this->detach($ctx->membership);
    }

    public function transferOwnership(OrganizationContext $ctx, OrganizationMember $newOwner): void
    {
        if ($ctx->role !== 'owner') {
            throw ApiException::make('organization.permission_denied', 'Only the owner can transfer ownership.', 403);
        }
        if ($newOwner->organization_id !== $ctx->organization->id || $newOwner->user_id === $ctx->membership->user_id) {
            throw ApiException::make('organization.invalid_new_owner', 'Choose another member of this organisation.', 422);
        }
        DB::transaction(function () use ($ctx, $newOwner) {
            $newOwner->forceFill(['role_id' => self::role('owner')->id])->save();
            $ctx->membership->forceFill(['role_id' => self::role('admin')->id])->save();
            $ctx->organization->forceFill(['owner_id' => $newOwner->user_id])->save();
        });
        $context = ['organization' => $ctx->organization->name, 'new_owner' => $newOwner->user->name];
        $this->notifier->send($ctx->membership->user, 'ownership_transferred', $context);
        $this->notifier->send($newOwner->user, 'ownership_transferred', $context);
    }

    private function detach(OrganizationMember $member): void
    {
        DB::transaction(function () use ($member) {
            // API tokens the member created for this organisation stop working with their membership.
            AccessToken::query()->where(['tokenable_type' => $member->user->getMorphClass(), 'tokenable_id' => $member->user_id, 'organization_id' => $member->organization_id])->delete();
            $this->audit->record('organization.member_removed', $member, ['user_id' => $member->user_id, 'role_id' => $member->role_id], null);
            $member->delete();
        });
    }

    private function sendInvitation(OrganizationInvitation $invitation, Organization $org, User $inviter, string $role, string $token): void
    {
        Notification::route('mail', $invitation->email)->notify(new TeamInvitation(
            $org->name, $inviter->name, ucfirst($role), $token, $invitation->expires_at->setTimezone($this->time->timezone())->format('j F Y'),
        ));
    }
}
