<?php

declare(strict_types=1);

namespace App\Modules\Identity\Notifications;

use App\Modules\Identity\Models\StaffUser;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Security notifications: sent for sign-ins from new devices, password and MFA changes, recovery-code
 * use, lockouts, linked social accounts and remote session revocation. Never contains secrets or links
 * that sign the person in.
 */
final class SecurityAlert extends Notification implements ShouldQueue
{
    use Queueable;

    public const TYPES = [
        'new_device' => 'New sign-in to your account',
        'password_changed' => 'Your password was changed',
        'password_set' => 'A password was added to your account',
        'mfa_enabled' => 'Two-factor authentication turned on',
        'mfa_disabled' => 'Two-factor authentication turned off',
        'mfa_reset' => 'Your two-factor authentication was reset by an administrator',
        'recovery_code_used' => 'A recovery code was used to sign in',
        'recovery_codes_low' => 'You are running out of recovery codes',
        'recovery_codes_regenerated' => 'New recovery codes were generated',
        'account_locked' => 'Your account was temporarily locked',
        'social_linked' => 'A sign-in method was linked to your account',
        'social_unlinked' => 'A sign-in method was removed from your account',
        'sessions_revoked' => 'You were signed out of other devices',
        'ownership_transferred' => 'Organisation ownership changed',
    ];

    /** @param array<string, string|int|null> $context */
    public function __construct(public readonly string $type, public readonly array $context = [])
    {
        $this->onQueue('notifications');
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $c = $this->context;
        $mail = (new MailMessage)->subject(self::TYPES[$this->type] ?? 'Security notice')->greeting('Hello '.($notifiable->name ?? '').',');

        $mail = match ($this->type) {
            'new_device' => $mail->line("Your account was signed in to from {$c['device']}.")->line('IP address: '.($c['ip'] ?? 'unknown').' · Time: '.($c['time'] ?? '')),
            'password_changed' => $mail->line('Your password was changed and your other sessions were signed out.'),
            'password_set' => $mail->line('A password was added to your account. You can now sign in with your email address and password.'),
            'mfa_enabled' => $mail->line('Two-factor authentication is now on. Keep your recovery codes somewhere safe.'),
            'mfa_disabled' => $mail->line('Two-factor authentication was turned off. Your account is now protected by your password alone.'),
            'mfa_reset' => $mail->line('An administrator reset your two-factor authentication. You will be asked to set it up again at your next sign-in.'),
            'recovery_code_used' => $mail->line('A recovery code was used to sign in. '.($c['remaining'] ?? 0).' recovery codes remain.'),
            'recovery_codes_low' => $mail->line('Only '.($c['remaining'] ?? 0).' recovery codes remain. Generate new ones from your security settings.'),
            'recovery_codes_regenerated' => $mail->line('New recovery codes were generated. Your old codes no longer work.'),
            'account_locked' => $mail->line('We locked sign-in to your account for '.($c['minutes'] ?? 15).' minutes after several failed attempts.')
                ->line('If this was not you, reset your password when the lock ends and turn on two-factor authentication.'),
            'social_linked' => $mail->line(ucfirst((string) ($c['provider'] ?? 'A provider')).' can now be used to sign in to your account.'),
            'social_unlinked' => $mail->line(ucfirst((string) ($c['provider'] ?? 'A provider')).' can no longer be used to sign in to your account.'),
            'sessions_revoked' => $mail->line(($c['count'] ?? 'All other').' sessions were signed out.'),
            'ownership_transferred' => $mail->line('Ownership of '.($c['organization'] ?? 'an organisation').' changed to '.($c['new_owner'] ?? 'another member').'.'),
            default => $mail->line('There was a security-related change to your account.'),
        };

        $settings = rtrim((string) config($notifiable instanceof StaffUser ? 'nelsis.admin_url' : 'nelsis.portal_url'), '/')
            .($notifiable instanceof StaffUser ? '/admin/security' : '/account/security');

        return $mail->action('Review security settings', $settings)
            ->line('If you did not make this change, reset your password immediately and contact support.');
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return ['type' => $this->type, 'title' => self::TYPES[$this->type] ?? 'Security notice', 'context' => $this->context];
    }
}
