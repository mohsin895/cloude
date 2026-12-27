<?php

declare(strict_types=1);

namespace App\Modules\Orders\Notifications;

use App\Core\Support\Money\MoneyMath;
use App\Modules\Orders\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Payment confirmed; services are being set up. */
final class PaymentReceived extends Notification implements ShouldQueue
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

        return (new MailMessage)->subject("Payment received for order {$o->number}")->greeting("Hello {$notifiable->name},")
            ->line("We have confirmed your payment of {$this->money($o)} for order {$o->number}.")
            ->line('We are now setting up your services and will email you when they are ready.')
            ->action('Track your order', $this->url($o));
    }

    private function url(Order $order): string
    {
        return rtrim((string) config('nelsis.portal_url'), '/').'/account/orders/'.$order->id;
    }

    private function money(Order $order): string
    {
        return $order->currency.' '.number_format((float) (string) $order->total->getAmount(), MoneyMath::minorDigits($order->currency));
    }
}
