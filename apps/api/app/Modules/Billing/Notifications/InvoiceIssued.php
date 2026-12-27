<?php

declare(strict_types=1);

namespace App\Modules\Billing\Notifications;

use App\Core\Support\Money\MoneyMath;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Services\InvoiceNumberAllocator;
use App\Modules\Billing\Services\InvoicePdf;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The invoice by email, with its PDF attached. Also used for payment reminders (with a reminder line). */
final class InvoiceIssued extends Notification
{
    use Queueable;

    public function __construct(public readonly Invoice $invoice, public readonly ?string $reminder = null) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $i = $this->invoice;
        $cur = $i->currency;
        $due = $i->total->minus($i->amount_paid)->minus($i->amount_credited);
        $money = fn ($x) => $cur.' '.number_format((float) (string) $x->getAmount(), MoneyMath::minorDigits($cur));
        $date = $i->due_at?->setTimezone(InvoiceNumberAllocator::timezone())->format('j M Y');
        $mail = (new MailMessage)
            ->subject(($this->reminder ? 'Reminder: ' : '')."Invoice {$i->number} from Nelsis Cloud".($this->reminder === 'overdue' ? ' is overdue' : ''))
            ->greeting('Hello,');
        if ($this->reminder === 'overdue') {
            $mail->line("Invoice {$i->number} for {$money($due)} was due on {$date} and is still unpaid.")
                ->line('Services on unpaid invoices are suspended after the grace period. Paying now keeps everything running.');
        } elseif ($this->reminder) {
            $mail->line("Invoice {$i->number} for {$money($due)} is due on {$date}.");
        } else {
            $mail->line("Invoice {$i->number} for {$money($i->total)} has been issued.".($due->isPositive() ? " It is due on {$date}." : ' It is already paid.'));
        }

        return $mail->action($due->isPositive() ? 'View and pay' : 'View invoice', rtrim((string) config('nelsis.portal_url'), '/').'/account/billing/invoices/'.$i->id)
            ->line('The invoice is attached as a PDF.')
            ->attachData(InvoicePdf::render($i), "{$i->number}.pdf", ['mime' => 'application/pdf']);
    }
}
