<?php

declare(strict_types=1);

use App\Modules\Companies\Models\OrganizationInvitation;
use App\Modules\Companies\Notifications\TeamInvitation;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    Notification::fake();
    RateLimiter::for('auth', fn () => Limit::none());
});

/** Invites and returns the plain token captured from the email. */
function inviteAndCapture($test, $org, string $token, string $email, string $role = 'technical'): string
{
    $test->postJson(api("organizations/{$org->id}/invitations"), ['email' => $email, 'role' => $role], $test->bearer($token))->assertCreated();
    $plain = null;
    Notification::assertSentTo(new AnonymousNotifiable, TeamInvitation::class, function (TeamInvitation $n, $channels, $notifiable) use ($email, &$plain) {
        if ($notifiable->routes['mail'] === strtolower($email)) {
            $plain = $n->token;
        }

        return true;
    });

    return $plain;
}

it('invites by email, previews safely and accepts for the matching account', function () {
    [$owner, $org] = $this->owner(['name' => 'Owner One']);
    $ownerToken = $this->signIn($owner);
    $plain = inviteAndCapture($this, $org, $ownerToken, 'Dev@Example.com');

    $this->postJson(api('invitations/preview'), ['token' => $plain])->assertOk()
        ->assertJsonPath('data.state', 'open')->assertJsonPath('data.organization', $org->name)->assertJsonPath('data.invited_by', 'Owner One')
        ->assertJsonPath('data.role', 'technical')->assertJsonPath('data.email_hint', 'd••@example.com')->assertJsonPath('data.account_exists', false);

    $stranger = $this->customer(['email' => 'stranger@example.com']);
    $this->postJson(api('invitations/accept'), ['token' => $plain], $this->bearer($this->signIn($stranger)))->assertForbidden()->assertJsonPath('code', 'organization.invitation_email_mismatch');

    $dev = $this->customer(['email' => 'dev@example.com']);
    $this->postJson(api('invitations/accept'), ['token' => $plain], $this->bearer($this->signIn($dev)))->assertOk()->assertJsonPath('data.organization_id', $org->id);
    expect($dev->fresh()->email_verified_at)->not->toBeNull();
    $this->postJson(api('invitations/preview'), ['token' => $plain])->assertJsonPath('data.state', 'accepted');
    $this->postJson(api('invitations/accept'), ['token' => $plain], $this->bearer($this->signIn($dev)))->assertStatus(410);
});

it('prevents duplicate, unauthorised and already-member invitations', function () {
    [$owner, $org] = $this->owner();
    $admin = $this->addMember($org, 'admin', ['email' => 'admin@example.com']);
    $tech = $this->addMember($org, 'technical');
    $ownerToken = $this->signIn($owner);
    $adminToken = $this->signIn($admin);

    inviteAndCapture($this, $org, $ownerToken, 'a@example.com');
    $this->postJson(api("organizations/{$org->id}/invitations"), ['email' => 'A@example.com', 'role' => 'billing'], $this->bearer($ownerToken))->assertStatus(409)->assertJsonPath('code', 'organization.invitation_exists');
    $this->postJson(api("organizations/{$org->id}/invitations"), ['email' => 'admin@example.com', 'role' => 'billing'], $this->bearer($ownerToken))->assertStatus(409)->assertJsonPath('code', 'organization.already_member');
    $this->postJson(api("organizations/{$org->id}/invitations"), ['email' => 'b@example.com', 'role' => 'admin'], $this->bearer($adminToken))->assertForbidden();
    $this->postJson(api("organizations/{$org->id}/invitations"), ['email' => 'b@example.com', 'role' => 'owner'], $this->bearer($ownerToken))->assertForbidden();
    $this->postJson(api("organizations/{$org->id}/invitations"), ['email' => 'b@example.com', 'role' => 'billing'], $this->bearer($this->signIn($tech)))->assertForbidden();
});

it('rotates the token on resend and stops revoked or expired invitations', function () {
    [$owner, $org] = $this->owner();
    $token = $this->signIn($owner);
    $first = inviteAndCapture($this, $org, $token, 'late@example.com');
    $invitation = OrganizationInvitation::query()->firstOrFail();

    Notification::fake();
    $this->postJson(api("organizations/{$org->id}/invitations/{$invitation->id}/resend"), [], $this->bearer($token))->assertOk();
    $this->postJson(api('invitations/preview'), ['token' => $first])->assertNotFound();
    expect($invitation->fresh()->send_count)->toBe(2);

    $invitation->forceFill(['expires_at' => now()->subMinute()])->save();
    $late = $this->customer(['email' => 'late@example.com']);
    $second = null;
    Notification::assertSentTo(new AnonymousNotifiable, TeamInvitation::class, function ($n) use (&$second) {
        $second = $n->token;

        return true;
    });
    $this->postJson(api('invitations/preview'), ['token' => $second])->assertJsonPath('data.state', 'expired');
    $this->postJson(api('invitations/accept'), ['token' => $second], $this->bearer($this->signIn($late)))->assertStatus(410);

    $this->deleteJson(api("organizations/{$org->id}/invitations/{$invitation->id}"), [], $this->bearer($token))->assertNoContent();
    $this->getJson(api("organizations/{$org->id}/invitations"), $this->bearer($token))->assertJsonCount(0, 'data');
});

it('limits how often one invitation can be resent', function () {
    [$owner, $org] = $this->owner();
    $token = $this->signIn($owner);
    inviteAndCapture($this, $org, $token, 'spam@example.com');
    $id = OrganizationInvitation::query()->value('id');
    foreach (range(2, 5) as $i) {
        $this->postJson(api("organizations/{$org->id}/invitations/{$id}/resend"), [], $this->bearer($token))->assertOk();
    }
    $this->postJson(api("organizations/{$org->id}/invitations/{$id}/resend"), [], $this->bearer($token))->assertStatus(429);
});
