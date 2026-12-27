<?php

declare(strict_types=1);

namespace App\Modules\Orders\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** One reminder about an idle cart, only for customers who opted in to marketing email. */
final class CartReminder extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $items)
    {
        $this->onQueue('notifications');
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('You left something in your cart')->greeting("Hello {$notifiable->name},")
            ->line($this->items === 1 ? 'There is 1 item waiting in your cart.' : "There are {$this->items} items waiting in your cart.")
            ->line('Prices are checked again when you open it, so you will always see the current price.')
            ->action('Open your cart', rtrim((string) config('nelsis.portal_url'), '/').'/cart')
            ->line('You get this email because you agreed to hear from us. You can change that in your account settings.');
    }
}
