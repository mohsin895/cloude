<?php

declare(strict_types=1);

namespace App\Modules\Support\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Support\Models\SpamRule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Anti-spam for everything people can type into support: tickets, offline-form messages and chat.
 *
 * Signed-in customers are trusted more than anonymous visitors but are still rate limited and scored.
 * The score adds up independent signals; at flag_score the item is accepted but hidden from the queue
 * (the sender is not told), at reject_score it is refused. Signals: honeypot field, too-fast or replayed
 * form token, link count and link shorteners, repeated identical text, disposable e-mail domains, and
 * staff-managed blocked senders and weighted terms.
 */
final class SpamGuard
{
    private const SHORTENERS = ['bit.ly', 'tinyurl.com', 't.co', 'goo.gl', 'is.gd', 'cutt.ly', 'rb.gy', 'shorturl.at'];

    /** @return string a signed, single-use token for a public form (issued when the form opens) */
    public function issueFormToken(): string
    {
        $payload = now()->getTimestamp().'.'.bin2hex(random_bytes(8));

        return $payload.'.'.hash_hmac('sha256', $payload, (string) config('app.key'));
    }

    /**
     * @param  string  $kind  ticket | offline | chat
     * @param  array{email?:?string, honeypot?:?string, form_token?:?string, user_id?:?string}  $signals
     * @return array{score:int, reasons:list<string>, verdict:string} verdict is ok, flag or reject
     */
    public function assess(string $kind, string $text, string $ip, array $signals = []): array
    {
        $score = 0;
        $reasons = [];
        $add = function (int $points, string $why) use (&$score, &$reasons) {
            $score += $points;
            $reasons[] = $why;
        };
        $email = isset($signals['email']) ? strtolower(trim((string) $signals['email'])) : null;
        $guest = empty($signals['user_id']);

        if (filled($signals['honeypot'] ?? null)) {
            $add(10, 'honeypot');
        }
        if ($guest) {
            $age = $this->tokenAge((string) ($signals['form_token'] ?? ''));
            if ($age === null) {
                $add(5, 'form_token_missing_or_replayed');
            } elseif ($age < (int) config('nelsis.support.spam.min_form_seconds')) {
                $add(5, 'submitted_too_fast');
            }
        }

        $links = preg_match_all('~https?://|www\.~i', $text);
        if ($links > 5) {
            $add(5, 'many_links');
        } elseif ($links > 2) {
            $add(2, 'several_links');
        }
        foreach (self::SHORTENERS as $s) {
            if (stripos($text, $s.'/') !== false) {
                $add(3, 'link_shortener');
                break;
            }
        }
        if (mb_strlen($text) > 30 && preg_match_all('/\p{Lu}/u', $text) / max(1, preg_match_all('/\p{L}/u', $text)) > 0.7) {
            $add(1, 'shouting');
        }
        $fingerprint = 'support:spam:fp:'.sha1(mb_strtolower((string) preg_replace('/\s+/', ' ', $text)));
        // Only longer texts are fingerprinted: short, common messages ("hello", "need help") are repeated by honest people.
        if (mb_strlen(trim($text)) >= 80) {
            $seen = (int) Cache::get($fingerprint, 0);
            if ($seen >= 1) {
                $add($guest ? 4 : 2, 'repeated_text');
            }
            Cache::put($fingerprint, $seen + 1, now()->addDay());
        }

        if ($email) {
            $domain = substr(strrchr($email, '@') ?: '', 1);
            if (in_array($domain, (array) config('nelsis.support.spam.disposable_domains'), true)) {
                $add(2, 'disposable_email');
            }
            foreach (SpamRule::query()->where('active', true)->whereIn('kind', ['email', 'domain'])->get() as $r) {
                if (($r->kind === 'email' && $email === strtolower($r->pattern)) || ($r->kind === 'domain' && $domain === strtolower($r->pattern))) {
                    $add(10, 'blocked_sender');
                }
            }
        }
        $lower = mb_strtolower($text);
        foreach (SpamRule::query()->where(['kind' => 'term', 'active' => true])->get() as $r) {
            if (str_contains($lower, mb_strtolower($r->pattern))) {
                $add($r->weight, 'term');
            }
        }

        $verdict = $score >= (int) config('nelsis.support.spam.reject_score') ? 'reject' : ($score >= (int) config('nelsis.support.spam.flag_score') ? 'flag' : 'ok');

        return ['score' => $score, 'reasons' => array_values(array_unique($reasons)), 'verdict' => $verdict];
    }

    /** Throws 429 when this IP, address or customer is sending too much of one kind of thing. */
    public function limit(string $kind, string $ip, ?string $email = null, ?string $userId = null): void
    {
        $perHour = ['ticket' => $userId ? 12 : 4, 'offline' => 4, 'chat' => $userId ? 10 : 5][$kind] ?? 5;
        $keys = ["support:{$kind}:ip:{$ip}" => $perHour * ($userId ? 3 : 1)];
        if ($email) {
            $keys["support:{$kind}:mail:".sha1(strtolower($email))] = $perHour;
        }
        if ($userId) {
            $keys["support:{$kind}:user:{$userId}"] = $perHour;
        }
        foreach ($keys as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                throw ApiException::make('support.rate_limited', 'You are sending requests too quickly. Please wait a while and try again.', 429, ['retry_after' => RateLimiter::availableIn($key)]);
            }
        }
        foreach (array_keys($keys) as $key) {
            RateLimiter::hit($key, 3600);
        }
    }

    /** Refuses a clear spam submission with a deliberately uninformative message. */
    public function enforce(array $assessment): void
    {
        if ($assessment['verdict'] === 'reject') {
            throw ApiException::make('support.not_accepted', 'We could not accept this message. If you need help, email us directly.', 422);
        }
    }

    /** @return int|null seconds since the token was issued; null when invalid, expired (1 h) or already used */
    private function tokenAge(string $token): ?int
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || ! ctype_digit($parts[0])) {
            return null;
        }
        if (! hash_equals(hash_hmac('sha256', $parts[0].'.'.$parts[1], (string) config('app.key')), $parts[2])) {
            return null;
        }
        $age = now()->getTimestamp() - (int) $parts[0];
        if ($age < 0 || $age > 3600 || ! Cache::add('support:formtoken:'.$parts[1], 1, 3600)) {
            return null;
        }

        return $age;
    }
}
