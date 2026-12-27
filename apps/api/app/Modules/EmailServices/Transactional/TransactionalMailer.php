<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Transactional;

use App\Modules\EmailServices\Mailbox\MailException;
use App\Modules\Providers\Models\ProviderAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sends the platform's own email through the configured transactional providers, in priority order, and records what happened.
 * "accepted" means a provider took the message; only a provider event (webhook) later says "delivered" or "bounced". It never
 * touches customer mailboxes. A recipient that hard-bounced or complained is suppressed and not mailed again.
 *
 *  - transient or config failure on one provider: the next provider is tried (the message was not accepted by the first).
 *  - permanent: this message is refused everywhere; stop.
 *  - ambiguous (the provider may have accepted it): stop and do not send it again from here. Duplicate password-reset or invoice
 *    emails are worse than a failed one the user can request again.
 */
final class TransactionalMailer
{
    /** @return array{id: string, status: string} */
    public function send(OutboundMail $mail): array
    {
        $to = strtolower(trim($mail->to));
        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw MailException::permanent('The recipient address is not valid.');
        }
        $id = strtolower((string) Str::ulid());
        $row = ['id' => $id, 'organization_id' => $mail->organizationId, 'category' => Str::limit($mail->category, 40, ''), 'to_address' => $to, 'from_address' => Str::limit($mail->from, 320, ''),
            'subject' => Str::limit($mail->subject, 255, ''), 'status' => 'queued', 'created_at' => now(), 'updated_at' => now()];
        if (SuppressionList::has($to)) {
            DB::table('transactional_messages')->insert(['status' => 'suppressed', 'detail' => 'The address is on the suppression list after an earlier hard bounce or complaint.'] + $row);

            return ['id' => $id, 'status' => 'suppressed'];
        }
        DB::table('transactional_messages')->insert($row);

        $accounts = $this->accounts();
        if ($accounts === []) {
            $this->set($id, ['status' => 'failed', 'detail' => 'No transactional email provider is configured.']);
            throw MailException::config('No transactional email provider is configured.');
        }
        $notes = [];
        foreach ($accounts as $account) {
            $settings = (array) $account->settings;
            $from = (string) ($settings['from_address'] ?? $mail->from);
            $out = new OutboundMail($to, $from, $settings['from_name'] ?? $mail->fromName, $mail->subject, $mail->text, $mail->html, $mail->replyTo, $mail->category, $mail->headers, $mail->organizationId);
            try {
                $r = TransactionalFactory::for($account)->send($out);
                $this->set($id, ['status' => 'accepted', 'provider_account_id' => $account->id, 'from_address' => $from, 'provider_message_id' => $r['id'], 'accepted_at' => now(), 'detail' => $notes ? implode(' ', $notes) : null]);

                return ['id' => $id, 'status' => 'accepted'];
            } catch (MailException $e) {
                if ($e->kind === 'transient' || $e->kind === 'config') {
                    $notes[] = $account->label.': '.$e->getMessage();
                    $account->forceFill(['last_check_ok' => false, 'last_health_at' => now(), 'last_health_message' => substr($e->getMessage(), 0, 300)])->save();

                    continue;
                }
                $this->set($id, ['status' => 'failed', 'provider_account_id' => $account->id, 'detail' => substr(implode(' ', $notes).' '.$account->label.': '.$e->getMessage(), 0, 1000)]);
                if ($e->reason === 'inactive_recipient') {
                    SuppressionList::add($to, 'bounce', $account->id, 'The provider reports this recipient as inactive.');
                }
                throw $e;
            }
        }
        $this->set($id, ['status' => 'failed', 'detail' => substr(implode(' ', $notes), 0, 1000)]);
        throw MailException::transient('No transactional email provider could accept the message.');
    }

    /** @return list<ProviderAccount> */
    private function accounts(): array
    {
        return ProviderAccount::query()->with('provider')->where('status', 'active')
            ->whereHas('provider', fn ($q) => $q->where('type', 'transactional_email')->where('status', 'active'))->get()
            ->filter(fn (ProviderAccount $a) => TransactionalFactory::supports((string) $a->provider?->adapter))
            ->sortBy(fn (ProviderAccount $a) => (int) (((array) $a->settings)['priority'] ?? 100))->values()->all();
    }

    /** @param array<string, mixed> $values */
    private function set(string $id, array $values): void
    {
        DB::table('transactional_messages')->where('id', $id)->update($values + ['updated_at' => now()]);
    }
}
