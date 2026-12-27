<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Services;

use Illuminate\Support\Facades\DB;

/**
 * The step-by-step setup for one mail domain, generated from its real state: every status below comes from the last DNS check or the
 * mail platform, never from "we sent the instructions". MX is deliberately near the end: moving it before the mailboxes exist loses mail.
 */
final class MailSetupGuide
{
    /** @param list<array<string, mixed>> $plan @return list<array<string, mixed>> */
    public static function steps(object $domain, array $plan, ?array $client): array
    {
        $rec = fn (string $purpose) => array_values(array_filter($plan, fn ($r) => $r['purpose'] === $purpose));
        $ready = $domain->ownership_status === 'verified' && $domain->provider_state === 'active';
        $boxes = DB::table('mailboxes')->where('mail_domain_id', $domain->id)->where('status', 'active')->count();
        $st = fn (string $s, bool $blocked = false) => $s === 'ok' ? 'done' : ($blocked ? 'blocked' : 'todo');

        $steps = [];
        $steps[] = ['key' => 'ownership', 'title' => 'Prove you own '.$domain->domain, 'status' => $domain->ownership_status === 'verified' ? 'done' : 'todo', 'records' => $rec('ownership'),
            'detail' => $domain->ownership_status === 'verified' ? 'Verified.' : 'Add this TXT record at the company that hosts your DNS, then press “Check now”. DNS changes can take from a few minutes up to the record’s TTL to appear.'];
        $steps[] = ['key' => 'mailboxes', 'title' => 'Create your mailboxes', 'status' => $boxes > 0 ? 'done' : ($ready ? 'todo' : 'blocked'), 'records' => [],
            'detail' => $ready ? ($boxes > 0 ? "{$boxes} active." : 'Create at least one mailbox before moving incoming mail.') : ($domain->ownership_status === 'verified' ? 'The domain is being set up on the mail platform.' : 'Available after the domain is verified.')];
        $steps[] = ['key' => 'migrate', 'title' => 'Bring over your old mail (optional)', 'status' => 'optional', 'records' => [],
            'detail' => 'From a mailbox’s page, start a migration. The mail platform copies the old mailbox over IMAP while your MX still points at the old provider, and keeps copying until you remove the job.'];
        $steps[] = ['key' => 'spf', 'title' => 'Authorise the mail platform to send (SPF)', 'status' => $st($domain->spf_status), 'records' => $rec('spf'),
            'detail' => 'If your domain already has an SPF record, do not add a second one: add our part to it.'];
        $steps[] = ['key' => 'dkim', 'title' => 'Sign your mail (DKIM)', 'status' => $domain->dkim_public_key ? $st($domain->dkim_status) : 'blocked', 'records' => $rec('dkim'),
            'detail' => $domain->dkim_public_key ? 'Publish the public key so receivers can verify your signature.' : 'The signing key is created when the domain is set up on the mail platform.'];
        $steps[] = ['key' => 'dmarc', 'title' => 'Set a DMARC policy (recommended)', 'status' => $st($domain->dmarc_status), 'records' => $rec('dmarc'),
            'detail' => 'Start with “none” to receive reports, then move to “quarantine” and “reject” once your mail passes SPF and DKIM.'];
        $steps[] = ['key' => 'mx', 'title' => $domain->mx_mode === 'external' ? 'Incoming mail stays with another provider' : 'Point incoming mail to your mailboxes (MX)', 'status' => $domain->mx_mode === 'external' ? 'info' : $st($domain->mx_status, ! $ready || $boxes === 0),
            'records' => $rec('mx'), 'detail' => $domain->mx_mode === 'external' ? 'MX is not managed here. Outgoing mail from these mailboxes still works.' : 'Do this last. Until it changes, new mail keeps arriving at your old provider.'];
        $steps[] = ['key' => 'clients', 'title' => 'Connect your phone and computer', 'status' => $client ? 'info' : 'blocked', 'records' => [], 'client' => $client,
            'detail' => $client ? 'Use these settings in any mail app, or open webmail.' : 'Available when the domain is active on the mail platform.'];

        return $steps;
    }
}
