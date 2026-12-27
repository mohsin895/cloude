<?php

declare(strict_types=1);

namespace App\Modules\Management\Notifications;

use App\Modules\Management\Models\Quotation;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells the organisation owner a quotation is waiting in their account. Prices are not in the email: they are read in the account. */
final class QuotationSent extends Notification
{
    public function __construct(private readonly Quotation $quotation) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = rtrim((string) config('nelsis.portal_url'), '/').'/account/quotations';

        return (new MailMessage)->subject('Quotation '.$this->quotation->number.' is ready for your review')
            ->line('We prepared a quotation for you: '.$this->quotation->title.'.')
            ->line('It is valid until '.$this->quotation->valid_until?->format('j M Y').'. Review it, then accept or decline in your account.')
            ->action('View quotation', $url);
    }
}
