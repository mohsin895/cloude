<?php

declare(strict_types=1);

namespace App\Modules\Orders\Notifications;

use App\Modules\Orders\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Everything in the order is set up. */
final class ServicesActive extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly Order $order)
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
        $o = $this->order;

        return (new MailMessage)->subject("Your order {$o->number} is ready")->greeting("Hello {$notifiable->name},")
            ->line("Everything in order {$o->number} is set up and active.")
            ->action('Go to your services', rtrim((string) config('nelsis.portal_url'), '/').'/account/services');
    }
}
