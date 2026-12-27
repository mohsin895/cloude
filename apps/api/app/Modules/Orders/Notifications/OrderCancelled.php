<?php

declare(strict_types=1);

namespace App\Modules\Orders\Notifications;

use App\Modules\Orders\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The order was cancelled (by the customer, by staff, or because it was not paid in time). */
final class OrderCancelled extends Notification implements ShouldQueue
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

        return (new MailMessage)->subject("Order {$o->number} cancelled")->greeting("Hello {$notifiable->name},")
            ->line("Order {$o->number} has been cancelled. Reason: {$this->reason}")
            ->line('You have not been charged for it. You can place a new order at any time.')
            ->action('View the order', $this->url($o));
    }

    private function url(Order $order): string
    {
        return rtrim((string) config('nelsis.portal_url'), '/').'/account/orders/'.$order->id;
    }
}
