<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Notifications;

use App\Modules\Catalog\Models\QuoteRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells the sales inbox about a custom configuration or enterprise pricing request. */
final class QuoteRequested extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly QuoteRequest $quote, public readonly ?string $product, public readonly ?string $plan)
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
        $q = $this->quote;

        return (new MailMessage)
            ->subject("[{$q->number}] Quote request".($this->product ? " — {$this->product}" : ''))
            ->replyTo($q->contact_email, $q->contact_name)
            ->line("From: {$q->contact_name} <{$q->contact_email}>".($q->company ? " — {$q->company}" : ''))
            ->line('Product: '.($this->product ?? 'Not specified').($this->plan ? " / {$this->plan}" : ''))
            ->line("Currency: {$q->currency}")
            ->line($q->requirements)
            ->line('Respond from the admin console: Catalog → Quote requests.');
    }
}
