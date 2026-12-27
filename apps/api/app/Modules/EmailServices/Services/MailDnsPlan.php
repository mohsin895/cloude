<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Services;

/**
 * The DNS records a mail domain needs, derived from the domain row and the mailbox platform's own settings. Nothing is invented:
 * host names come from the provider account, the DKIM key from what the platform generated, the ownership token from the domain.
 * Names are relative to the zone ("@" is the apex), the way dns_records stores them.
 */
final class MailDnsPlan
{
    /**
     * @param  array{mail_host?: string, mx_hosts?: list<array{host: string, priority: int}>, spf_include?: string}  $settings  the provider account's settings
     * @param  array{selector: string, public_key: string, txt?: string}|null  $dkim
     * @return list<array{key: string, purpose: string, type: string, name: string, content: string, priority: ?int, ttl: int, required: bool, why: string}>
     */
    public static function records(object $domain, array $settings, ?array $dkim): array
    {
        $host = (string) ($settings['mail_host'] ?? '');
        $mx = $settings['mx_hosts'] ?? ($host !== '' ? [['host' => $host, 'priority' => 10]] : []);
        $out = [];
        $out[] = ['key' => 'ownership', 'purpose' => 'ownership', 'type' => 'TXT', 'name' => '_nelsis-verify', 'content' => 'nelsis-verify='.$domain->verification_token, 'priority' => null, 'ttl' => 3600, 'required' => true,
            'why' => 'Proves you control this domain. Mailboxes cannot be created until it is found.'];
        if ($domain->mx_mode === 'hosted') {
            foreach ($mx as $i => $m) {
                $out[] = ['key' => 'mx'.$i, 'purpose' => 'mx', 'type' => 'MX', 'name' => '@', 'content' => strtolower(rtrim($m['host'], '.')), 'priority' => (int) $m['priority'], 'ttl' => 3600, 'required' => true,
                    'why' => 'Sends incoming mail for this domain to your mailboxes. Change it last, after the mailboxes exist and mail is migrated.'];
            }
        }
        if ($host !== '' || ! empty($settings['spf_include'])) {
            $out[] = ['key' => 'spf', 'purpose' => 'spf', 'type' => 'TXT', 'name' => '@', 'content' => self::spf($settings), 'priority' => null, 'ttl' => 3600, 'required' => true,
                'why' => 'Tells other servers which servers may send mail for your domain. A domain may have only one SPF record: if you already have one, add our part to it.'];
        }
        if ($dkim) {
            $out[] = ['key' => 'dkim', 'purpose' => 'dkim', 'type' => 'TXT', 'name' => $dkim['selector'].'._domainkey', 'content' => self::dkimValue($dkim), 'priority' => null, 'ttl' => 3600, 'required' => true,
                'why' => 'Lets receivers check that mail from your domain was not changed on the way.'];
        }
        $out[] = ['key' => 'dmarc', 'purpose' => 'dmarc', 'type' => 'TXT', 'name' => '_dmarc', 'content' => self::dmarc($domain), 'priority' => null, 'ttl' => 3600, 'required' => false,
            'why' => 'Tells receivers what to do with mail that fails SPF and DKIM, and where to send reports. Start with "none", read the reports, then tighten.'];
        if ($host !== '' && $domain->mx_mode === 'hosted') {
            foreach (['autoconfig', 'autodiscover'] as $n) {
                $out[] = ['key' => $n, 'purpose' => 'autoconfig', 'type' => 'CNAME', 'name' => $n, 'content' => strtolower($host), 'priority' => null, 'ttl' => 3600, 'required' => false,
                    'why' => 'Lets Thunderbird, Outlook and phones configure a mailbox from just the address and password.'];
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $settings */
    public static function spf(array $settings): string
    {
        $inc = (string) ($settings['spf_include'] ?? '');

        return 'v=spf1 '.($inc !== '' ? "include:{$inc}" : 'a:'.strtolower((string) ($settings['mail_host'] ?? ''))).' ~all';
    }

    /** @param array{selector: string, public_key: string, txt?: string} $dkim */
    public static function dkimValue(array $dkim): string
    {
        $txt = trim((string) ($dkim['txt'] ?? ''));

        return $txt !== '' ? $txt : 'v=DKIM1; k=rsa; p='.preg_replace('/\s+/', '', $dkim['public_key']);
    }

    public static function dmarc(object $domain): string
    {
        $rua = trim((string) ($domain->dmarc_report_address ?? ''));

        return 'v=DMARC1; p='.($domain->dmarc_policy ?? 'none').($rua !== '' ? "; rua=mailto:{$rua}" : '');
    }

    /** The domain's own part of an SPF record, with our mechanism added before the final "all". */
    public static function mergeSpf(string $existing, array $settings): string
    {
        $mechanism = ! empty($settings['spf_include']) ? 'include:'.$settings['spf_include'] : 'a:'.strtolower((string) ($settings['mail_host'] ?? ''));
        $tokens = preg_split('/\s+/', trim($existing)) ?: [];
        if (in_array($mechanism, $tokens, true)) {
            return implode(' ', $tokens);
        }
        $i = count($tokens);
        foreach ($tokens as $n => $t) {
            if (preg_match('/^[-~+?]?all$/', $t) || str_starts_with($t, 'redirect=')) {
                $i = $n;
                break;
            }
        }
        array_splice($tokens, $i, 0, [$mechanism]);

        return implode(' ', $tokens);
    }
}
