<?php

declare(strict_types=1);

namespace App\Modules\Domains\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A domain is about to expire (or has). The pay link opens the domain, where "Renew" adds it to the cart. */
final class ExpiryReminder extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $domainId, public readonly string $fqdn, public readonly string $expiresOn, public readonly int $daysLeft, public readonly bool $autoRenew)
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
        $when = $this->daysLeft < 0 ? 'expired on '.$this->expiresOn : "expires on {$this->expiresOn} ({$this->daysLeft} ".($this->daysLeft === 1 ? 'day' : 'days').' from now)';
        $m = (new MailMessage)->subject($this->daysLeft < 0 ? "{$this->fqdn} has expired" : "{$this->fqdn} expires in {$this->daysLeft} ".($this->daysLeft === 1 ? 'day' : 'days'))
            ->greeting("Hello {$notifiable->name},")->line("Your domain {$this->fqdn} {$when}.");
        if ($this->daysLeft >= 0) {
            $m->line('Renew it before then so your website and email keep working.');
        } else {
            $m->line('It may stop working and can be lost if it is not renewed soon. Registries add fees for late renewal.');
        }
        if ($this->autoRenew) {
            $m->line('Auto-renew is on: we remind you and prepare the renewal, but a renewal is only completed once it is paid.');
        }

        return $m->action('Renew '.$this->fqdn, rtrim((string) config('nelsis.portal_url'), '/').'/account/domains/'.$this->domainId.'?renew=1');
    }
}
