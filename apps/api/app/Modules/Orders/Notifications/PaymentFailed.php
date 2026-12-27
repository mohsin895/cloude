<?php

declare(strict_types=1);

namespace App\Modules\Orders\Notifications;

use App\Modules\Orders\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A payment attempt did not go through; the order is still open. */
final class PaymentFailed extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly Order $order, public readonly string $reason)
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

        return (new MailMessage)->subject("Payment for order {$o->number} did not go through")->greeting("Hello {$notifiable->name},")
            ->line("Your payment for order {$o->number} did not go through: {$this->reason}")
            ->line('No money was taken for this attempt. Your order is still open, so you can try again or choose another payment method.')
            ->action('Try again', $this->url($o));
    }

    private function url(Order $order): string
    {
        return rtrim((string) config('nelsis.portal_url'), '/').'/account/orders/'.$order->id;
    }
}
