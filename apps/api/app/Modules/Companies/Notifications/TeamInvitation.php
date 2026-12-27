<?php

declare(strict_types=1);

namespace App\Modules\Companies\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class TeamInvitation extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $organization,
        public readonly string $inviter,
        public readonly string $role,
        public readonly string $token,
        public readonly string $expiresOn,
    ) {
        $this->onQueue('notifications');
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = rtrim((string) config('nelsis.portal_url'), '/').'/invite?'.http_build_query(['token' => $this->token]);

        return (new MailMessage)
            ->subject("{$this->inviter} invited you to {$this->organization} on NELSIS CLOUD")
            ->line("{$this->inviter} invited you to join {$this->organization} as {$this->role}.")
            ->action('Review invitation', $url)
            ->line("This invitation expires on {$this->expiresOn}. If you were not expecting it, you can ignore this email.");
    }
}
