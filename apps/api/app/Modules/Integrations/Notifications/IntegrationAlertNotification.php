<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Notifications;

use App\Modules\Integrations\Models\IntegrationAlert;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class IntegrationAlertNotification extends Notification
{
    public function __construct(private readonly IntegrationAlert $alert) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $base = rtrim((string) config('nelsis.admin_url', config('app.url')), '/');

        return (new MailMessage)->subject('['.strtoupper($this->alert->severity).'] Integration alert')
            ->line($this->alert->message)
            ->action('Open the integration center', $base.'/admin/integrations/alerts')
            ->line('You get one email per alert, not one per failed check. It resolves by itself when the connection recovers.');
    }
}
