<?php

declare(strict_types=1);

namespace App\Modules\Status\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class StatusAnnouncement extends Notification
{
    public function __construct(private readonly string $title, private readonly string $state, private readonly string $latest, private readonly string $unsubscribeUrl) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('[Nelsis status] '.$this->title)->line($this->title)->line('Status: '.$this->state)->line($this->latest)
            ->action('View status page', rtrim((string) config('nelsis.portal_url'), '/').'/status')
            ->line('You receive this because you subscribed to Nelsis status updates. Unsubscribe: '.$this->unsubscribeUrl);
    }
}
