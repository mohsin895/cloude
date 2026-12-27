<?php

declare(strict_types=1);

namespace App\Modules\Marketing\Notifications;

use App\Modules\Marketing\Models\Lead;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class NewLeadReceived extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly Lead $lead)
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
        return (new MailMessage)
            ->subject("[{$this->lead->reference}] New {$this->lead->topic} enquiry")
            ->replyTo($this->lead->email, $this->lead->name)
            ->line("From: {$this->lead->name} <{$this->lead->email}>".($this->lead->company ? " — {$this->lead->company}" : ''))
            ->line('Topic: '.$this->lead->topic)
            ->line($this->lead->message);
    }
}
