<?php

declare(strict_types=1);

namespace App\Modules\Orders\Notifications;

use App\Core\Support\Money\MoneyMath;
use App\Modules\Orders\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Order confirmation with what happens next. */
final class OrderPlaced extends Notification implements ShouldQueue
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
        $mail = (new MailMessage)->subject("Order {$o->number} received")->greeting("Hello {$notifiable->name},")
            ->line("Thank you. We have received order {$o->number}.");
        foreach ($o->items()->get() as $item) {
            $mail->line("• {$item->description}");
        }
        $mail->line("Total due: {$this->money($o)}");
        if ($o->total->isPositive()) {
            $mail->line('Please pay by '.$o->payment_due_at?->setTimezone(config('nelsis.display_timezone'))->format('j M Y, g:i a').'. Unpaid orders are cancelled after that.');
            $mail->action('Pay for your order', $this->url($o));
        } else {
            $mail->action('Track your order', $this->url($o));
        }

        return $mail;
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
