<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Services;

use App\Modules\EmailServices\Mailbox\MailboxProviderAdapter;
use Illuminate\Support\Facades\DB;

/**
 * Client connection settings (IMAP, POP3, SMTP) and the spam / anti-phishing profile. Host names and ports come from the mailbox
 * platform account's own settings; if the platform has no mail host configured the settings are reported as unavailable rather than guessed.
 */
final class MailSettings
{
    /** level → [tag score, reject score] */
    private const SCORES = ['relaxed' => [8, 20], 'balanced' => [6, 15], 'strict' => [4, 10]];

    /** @param array<string, mixed> $settings @return array<string, mixed>|null */
    public static function client(object $domain, array $settings): ?array
    {
        $host = (string) ($settings['mail_host'] ?? '');
        if ($host === '' || $domain->provider_state !== 'active') {
            return null;
        }
        $web = (string) ($settings['webmail_url'] ?? '');

        return [
            'username' => 'the full email address, for example name@'.$domain->domain,
            'imap' => ['host' => $host, 'port' => (int) ($settings['imap_port'] ?? 993), 'security' => 'SSL/TLS', 'authentication' => 'Normal password'],
            'pop3' => ['host' => $host, 'port' => (int) ($settings['pop_port'] ?? 995), 'security' => 'SSL/TLS', 'authentication' => 'Normal password'],
            'smtp' => ['host' => $host, 'port' => (int) ($settings['smtp_port'] ?? 465), 'security' => 'SSL/TLS', 'authentication' => 'Normal password',
                'alternative' => ['port' => (int) ($settings['submission_port'] ?? 587), 'security' => 'STARTTLS']],
            'webmail' => $web !== '' ? $web : null,
            'notes' => ['Use the full email address as the user name, for both receiving and sending.', 'Sending requires signing in; there is no open relay.'],
        ];
    }

    /** @return array{tag: int, reject: int, string: string} */
    public static function score(string $level, bool $phishing): array
    {
        [$tag, $reject] = self::SCORES[$level] ?? self::SCORES['balanced'];
        if ($phishing) {
            $reject = max($tag + 2, (int) floor($reject * 0.8)); // tighter reject threshold: suspicious mail is refused sooner
        }

        return ['tag' => $tag, 'reject' => $reject, 'string' => "{$tag},{$reject}"];
    }

    /** @return array<string, mixed> */
    public static function profile(object $domain): array
    {
        $s = self::score($domain->spam_level, (bool) $domain->phishing_protection);

        return ['spam_level' => $domain->spam_level, 'phishing_protection' => (bool) $domain->phishing_protection, 'tag_score' => $s['tag'], 'reject_score' => $s['reject'],
            'allow_senders' => (array) json_decode((string) $domain->allow_senders, true), 'block_senders' => (array) json_decode((string) $domain->block_senders, true)];
    }

    /**
     * Pushes a spam profile to the platform: the score to every mailbox of the domain (or to one new mailbox), then the sender lists.
     *
     * @param  array<string, mixed>  $p  operation params: mailbox_id, or domain_settings
     * @return array<string, mixed>
     */
    public function applyToPlatform(object $domain, MailboxProviderAdapter $a, array $p): array
    {
        $cfg = $p['domain_settings'] ?? null;
        $level = $cfg['spam_level'] ?? $domain->spam_level;
        $phishing = (bool) ($cfg['phishing_protection'] ?? $domain->phishing_protection);
        $score = self::score($level, $phishing)['string'];
        $boxes = DB::table('mailboxes')->where('mail_domain_id', $domain->id)->whereIn('status', ['active', 'suspended'])->when(! empty($p['mailbox_id']), fn ($q) => $q->where('id', $p['mailbox_id']))->get();
        foreach ($boxes as $b) {
            $a->setSpamScore($b->local_part.'@'.$domain->domain, $score);
        }
        if ($cfg && ($a->capabilities()['sender_lists'] ?? false)) {
            $a->setSenderList($domain->domain, 'wl', (array) $cfg['allow_senders']);
            $a->setSenderList($domain->domain, 'bl', (array) $cfg['block_senders']);
        }

        return ['score' => $score, 'mailboxes' => $boxes->count(), 'verified' => false];
    }
}
