<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Services;

/**
 * Checks a mail domain against real DNS answers. A status is only ever "ok" when the record that was actually returned satisfies the
 * rule; a lookup that fails gives "unknown", never a guess. This reports what resolvers see now: DNS caches mean a change can take up
 * to its TTL to show.
 *
 * @phpstan-type Check array{status: string, detail: string, found: list<string>}
 */
final class MailDnsVerifier
{
    public function __construct(private readonly DnsResolver $dns) {}

    /**
     * @param  array<string, mixed>  $settings
     * @return array{ownership: array, mx: array, spf: array, dkim: array, dmarc: array, autoconfig: array, dmarc_policy: ?string, failed: bool}
     */
    public function check(object $domain, array $settings): array
    {
        $d = strtolower($domain->domain);
        $failed = false;
        $res = [
            'ownership' => $this->ownership($d, (string) $domain->verification_token, $failed),
            'mx' => $this->mx($d, $domain->mx_mode, $settings, $failed),
            'spf' => $this->spf($d, $domain->mx_mode, $settings, $failed),
            'dkim' => $this->dkim($d, $domain, $failed),
            'dmarc' => $this->dmarc($d, $failed),
            'autoconfig' => $this->autoconfig($d, $settings, $failed),
        ];
        $res['dmarc_policy'] = $res['dmarc']['policy'] ?? null;
        $res['failed'] = $failed;

        return $res;
    }

    /** @return array<string, mixed> */
    private function ownership(string $d, string $token, bool &$failed): array
    {
        $txt = $this->dns->txt('_nelsis-verify.'.$d);
        if ($txt === null) {
            $failed = true;

            return ['status' => 'unknown', 'detail' => 'The DNS lookup failed. Try again in a minute.', 'found' => []];
        }
        foreach ($txt as $t) {
            if ($token !== '' && hash_equals('nelsis-verify='.$token, trim($t))) {
                return ['status' => 'ok', 'detail' => 'The verification record was found.', 'found' => [$t]];
            }
        }

        return ['status' => 'missing', 'detail' => $txt === [] ? 'The verification record is not in DNS yet.' : 'A record exists at _nelsis-verify but its value does not match this domain’s code.', 'found' => $txt];
    }

    /** @param array<string, mixed> $settings @return array<string, mixed> */
    private function mx(string $d, string $mode, array $settings, bool &$failed): array
    {
        $mx = $this->dns->mx($d);
        if ($mx === null) {
            $failed = true;

            return ['status' => 'unknown', 'detail' => 'The DNS lookup failed. Try again in a minute.', 'found' => []];
        }
        usort($mx, fn ($a, $b) => $a['priority'] <=> $b['priority']);
        $found = array_map(fn ($m) => $m['priority'].' '.$m['host'], $mx);
        if ($mode === 'external') {
            return ['status' => 'external', 'detail' => 'Incoming mail is handled by another provider (MX is not managed here).', 'found' => $found];
        }
        $ours = array_map(fn ($m) => strtolower(rtrim($m['host'], '.')), $settings['mx_hosts'] ?? [['host' => $settings['mail_host'] ?? '']]);
        if ($mx === []) {
            return ['status' => 'missing', 'detail' => 'No MX record. Mail for this domain cannot be delivered yet.', 'found' => []];
        }
        $best = $mx[0]['priority'];
        $leading = array_filter($mx, fn ($m) => $m['priority'] === $best);
        $leadsOurs = $leading !== [] && count(array_filter($leading, fn ($m) => ! in_array($m['host'], $ours, true))) === 0;
        if (! $leadsOurs) {
            $other = array_values(array_unique(array_map(fn ($m) => $m['host'], array_filter($leading, fn ($m) => ! in_array($m['host'], $ours, true)))));

            return ['status' => 'invalid', 'detail' => 'Mail for this domain is still delivered to '.implode(', ', $other).' first.', 'found' => $found];
        }

        return ['status' => 'ok', 'detail' => 'Incoming mail is delivered to your mailboxes.', 'found' => $found];
    }

    /** @param array<string, mixed> $settings @return array<string, mixed> */
    private function spf(string $d, string $mode, array $settings, bool &$failed): array
    {
        $txt = $this->dns->txt($d);
        if ($txt === null) {
            $failed = true;

            return ['status' => 'unknown', 'detail' => 'The DNS lookup failed. Try again in a minute.', 'found' => []];
        }
        $spf = array_values(array_filter($txt, fn ($t) => preg_match('/^v=spf1(\s|$)/i', trim($t))));
        if ($spf === []) {
            return ['status' => 'missing', 'detail' => 'No SPF record. Mail from your domain is more likely to be treated as spam.', 'found' => []];
        }
        if (count($spf) > 1) {
            return ['status' => 'invalid', 'detail' => 'The domain has '.count($spf).' SPF records. Only one is allowed; merge them into one.', 'found' => $spf];
        }
        $tokens = preg_split('/\s+/', strtolower(trim($spf[0]))) ?: [];
        $want = ! empty($settings['spf_include']) ? 'include:'.strtolower((string) $settings['spf_include']) : 'a:'.strtolower((string) ($settings['mail_host'] ?? ''));
        $lookups = count(array_filter($tokens, fn ($t) => (bool) preg_match('/^[-~+?]?(include:|a$|a:|mx$|mx:|ptr|exists:|redirect=)/', $t)));
        if (in_array('+all', $tokens, true) || in_array('all', $tokens, true)) {
            return ['status' => 'invalid', 'detail' => 'The record allows every server on the internet to send as your domain ("+all").', 'found' => $spf];
        }
        if ($lookups > 10) {
            return ['status' => 'invalid', 'detail' => 'The record needs more than 10 DNS lookups, which receivers treat as an error.', 'found' => $spf];
        }
        $ok = in_array($want, $tokens, true) || ($mode === 'hosted' && in_array('mx', $tokens, true));
        if (! $ok) {
            return ['status' => 'invalid', 'detail' => 'The record does not include your mail platform ('.$want.').', 'found' => $spf];
        }

        return ['status' => 'ok', 'detail' => 'The record authorises your mail platform.', 'found' => $spf];
    }

    /** @return array<string, mixed> */
    private function dkim(string $d, object $domain, bool &$failed): array
    {
        if (! $domain->dkim_selector || ! $domain->dkim_public_key) {
            return ['status' => 'unknown', 'detail' => 'The signing key has not been created yet.', 'found' => []];
        }
        $name = $domain->dkim_selector.'._domainkey.'.$d;
        $txt = $this->dns->txt($name);
        if ($txt === null) {
            $failed = true;

            return ['status' => 'unknown', 'detail' => 'The DNS lookup failed. Try again in a minute.', 'found' => []];
        }
        $recs = array_values(array_filter($txt, fn ($t) => (bool) preg_match('/(^|;)\s*p\s*=/i', $t)));
        if ($recs === []) {
            return ['status' => 'missing', 'detail' => 'No DKIM record at '.$domain->dkim_selector.'._domainkey yet.', 'found' => []];
        }
        $want = preg_replace('/\s+/', '', (string) $domain->dkim_public_key);
        foreach ($recs as $r) {
            if (preg_match('/p\s*=\s*([A-Za-z0-9+\/=\s]+)/', $r, $m) && preg_replace('/\s+/', '', $m[1]) === $want) {
                return ['status' => 'ok', 'detail' => 'The signing key in DNS matches the key your mail platform signs with.', 'found' => [substr($r, 0, 120).'…']];
            }
        }

        return ['status' => 'invalid', 'detail' => 'A DKIM record exists but its key does not match the one your mail platform signs with.', 'found' => [substr($recs[0], 0, 120).'…']];
    }

    /** @return array<string, mixed> */
    private function dmarc(string $d, bool &$failed): array
    {
        $txt = $this->dns->txt('_dmarc.'.$d);
        if ($txt === null) {
            $failed = true;

            return ['status' => 'unknown', 'detail' => 'The DNS lookup failed. Try again in a minute.', 'found' => [], 'policy' => null];
        }
        $recs = array_values(array_filter($txt, fn ($t) => (bool) preg_match('/^v=DMARC1\s*(;|$)/i', trim($t))));
        if ($recs === []) {
            return ['status' => 'missing', 'detail' => 'No DMARC record. Receivers get no instruction about spoofed mail.', 'found' => [], 'policy' => null];
        }
        if (count($recs) > 1) {
            return ['status' => 'invalid', 'detail' => 'More than one DMARC record exists; receivers ignore all of them.', 'found' => $recs, 'policy' => null];
        }
        if (! preg_match('/(^|;)\s*p\s*=\s*(none|quarantine|reject)\s*(;|$)/i', $recs[0], $m)) {
            return ['status' => 'invalid', 'detail' => 'The DMARC record has no valid p= policy (none, quarantine or reject).', 'found' => $recs, 'policy' => null];
        }
        $p = strtolower($m[2]);

        return ['status' => 'ok', 'detail' => $p === 'none' ? 'DMARC is monitoring only (p=none). Move to quarantine or reject once reports look clean.' : "DMARC enforces p={$p}.", 'found' => $recs, 'policy' => $p];
    }

    /** @param array<string, mixed> $settings @return array<string, mixed> */
    private function autoconfig(string $d, array $settings, bool &$failed): array
    {
        $host = strtolower((string) ($settings['mail_host'] ?? ''));
        $ok = 0;
        $found = [];
        foreach (['autoconfig', 'autodiscover'] as $n) {
            $c = $this->dns->cname("{$n}.{$d}");
            if ($c === null) {
                $failed = true;

                continue;
            }
            foreach ($c as $t) {
                $found[] = "{$n} → {$t}";
                $ok += $t === $host ? 1 : 0;
            }
        }

        return ['status' => $ok === 2 ? 'ok' : 'missing', 'detail' => $ok === 2 ? 'Mail apps can configure themselves.' : 'Optional: add the autoconfig and autodiscover records so mail apps can configure themselves.', 'found' => $found];
    }
}
