<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A mailbox has used 80, 90 or 100 percent of its storage. */
final class MailboxQuotaWarning extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $domainId, public readonly string $address, public readonly int $percent, public readonly int $usedMb, public readonly int $quotaMb)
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
        $full = $this->percent >= 100;
        $m = (new MailMessage)->subject($full ? "{$this->address} is full" : "{$this->address} is {$this->percent}% full")
            ->greeting("Hello {$notifiable->name},")
            ->line("The mailbox {$this->address} is using {$this->usedMb} MB of its {$this->quotaMb} MB.");
        $m->line($full ? 'New mail to this address may be rejected until space is freed or the storage is increased.' : 'Delete old mail or increase this mailbox’s storage before it fills up.');

        return $m->action('Manage mailbox', rtrim((string) config('nelsis.portal_url'), '/').'/account/email/'.$this->domainId);
    }
}
