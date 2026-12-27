<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Notifications;

use App\Core\Support\Money\MoneyMath;
use App\Modules\Catalog\Models\QuoteRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;

/** Sends the priced quote to the person who asked for it. */
final class QuoteReady extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly QuoteRequest $quote)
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
        $cycle = (string) DB::table('billing_cycles')->where('code', $q->quoted_cycle)->value('label');
        $fmt = fn (?string $a) => $q->currency.' '.number_format(MoneyMath::toMinor(MoneyMath::of($a ?? '0', $q->currency)) / 100, 2);
        $mail = (new MailMessage)
            ->subject("Your NELSIS CLOUD quote {$q->number}")
            ->greeting("Hello {$q->contact_name},")
            ->line('Here is the price for the configuration you asked about.')
            ->line("Recurring: {$fmt($q->quoted_recurring)} ({$cycle})")
            ->line("Setup: {$fmt($q->quoted_setup)}")
            ->line('Valid until: '.$q->valid_until?->setTimezone(config('nelsis.display_timezone', 'Asia/Dhaka'))->format('j M Y'))
            ->line($q->quoted_terms ?? '');
        if ($q->organization_id) {
            $mail->action('Review the quote', rtrim((string) config('nelsis.portal_url'), '/').'/account/quotes');
        } else {
            $mail->line('Reply to this email to accept the quote or ask questions.');
        }

        return $mail;
    }
}
