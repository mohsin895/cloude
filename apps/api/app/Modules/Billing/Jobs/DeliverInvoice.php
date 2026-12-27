<?php

declare(strict_types=1);

namespace App\Modules\Billing\Jobs;

use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Notifications\InvoiceIssued;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Emails an invoice once. A resend (staff or customer asked) passes $resend; otherwise an invoice that
 * already has sent_at is skipped, so retries and duplicate dispatches send nothing twice.
 */
final class DeliverInvoice implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $timeout = 90;

    /** @var list<int> */
    public array $backoff = [60, 300, 900, 3600];

    public function __construct(public readonly string $invoiceId, public readonly bool $resend = false, public readonly ?string $reminder = null)
    {
        $this->onQueue('notifications');
    }

    public function handle(): void
    {
        $invoice = Invoice::query()->find($this->invoiceId);
        if (! $invoice || $invoice->status === 'draft' || $invoice->status === 'void' || (! $this->resend && ! $this->reminder && $invoice->sent_at)) {
            return;
        }
        $to = self::recipients($invoice->organization_id);
        if ($to === []) {
            return;
        }
        Notification::route('mail', $to)->notify(new InvoiceIssued($invoice, $this->reminder));
        if (! $this->reminder) {
            $invoice->forceFill(['sent_at' => now()])->save();
        }
    }

    /** The organisation's billing email, else its owner and billing members. @return list<string> */
    public static function recipients(string $organizationId): array
    {
        $billing = DB::table('organizations')->where('id', $organizationId)->value('billing_email');
        if ($billing) {
            return [(string) $billing];
        }

        return DB::table('organization_members as m')->join('users as u', 'u.id', '=', 'm.user_id')->join('roles as r', 'r.id', '=', 'm.role_id')
            ->where('m.organization_id', $organizationId)->where('r.guard', 'customer')->whereIn('r.slug', ['owner', 'billing'])->pluck('u.email')->unique()->values()->all();
    }
}
