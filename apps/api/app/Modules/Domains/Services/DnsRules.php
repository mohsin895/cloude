<?php

declare(strict_types=1);

namespace App\Modules\Domains\Services;

use App\Core\Exceptions\ApiException;
use Illuminate\Validation\Rule;

/** DNS record validation, shared by the customer API, staff tools and the import from a registrar. */
final class DnsRules
{
    public const TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'NS', 'SRV', 'CAA'];

    private const HOST = '/^(?=.{1,253}\.?$)([a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9])?\.)*[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9])?\.?$/i';

    public const NAME = '/^(@|\*|(\*\.)?[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?(\.[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?)*)$/i';

    /** @param array{type:string, name:string, content:string, priority?:?int} $r */
    public static function key(array $r): string
    {
        $c = in_array($r['type'], ['CNAME', 'NS', 'MX'], true) ? strtolower(rtrim($r['content'], '.')) : $r['content'];
        if ($r['type'] === 'SRV') {
            $c = strtolower(rtrim($c, '.'));
        }

        return $r['type'].'|'.strtolower($r['name']).'|'.$c.'|'.($r['priority'] ?? '');
    }

    /** Returns a clean row for a record the registrar has, or null when it does not satisfy our own rules. @param array<string,mixed> $r @return array<string,mixed>|null */
    public static function importable(array $r): ?array
    {
        try {
            $content = trim((string) $r['content']);
            self::checkContent((string) $r['type'], $content, fn (string $m) => throw new \InvalidArgumentException($m));
            if (! preg_match(self::NAME, (string) $r['name']) || ($r['type'] === 'CNAME' && $r['name'] === '@')) {
                return null;
            }
            if (in_array($r['type'], ['MX', 'SRV'], true) && $r['priority'] === null) {
                return null;
            }
        } catch (\InvalidArgumentException) {
            return null;
        }

        return ['type' => $r['type'], 'name' => strtolower((string) $r['name']), 'content' => $content, 'ttl' => max(60, min(604800, (int) $r['ttl'])), 'priority' => in_array($r['type'], ['MX', 'SRV'], true) ? (int) $r['priority'] : null];
    }

    /** @param callable(string):never $fail */
    public static function checkContent(string $type, string $content, callable $fail): void
    {
        match ($type) {
            'A' => filter_var($content, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ?: $fail('Enter an IPv4 address such as 203.0.113.10.'),
            'AAAA' => filter_var($content, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ?: $fail('Enter an IPv6 address such as 2001:db8::1.'),
            'CNAME', 'NS', 'MX' => preg_match(self::HOST, $content) ?: $fail('Enter a host name such as mail.example.com.'),
            'SRV' => preg_match('/^\d{1,5} \d{1,5} \S+$/', $content) ?: $fail('Enter "weight port target", e.g. "5 5060 sip.example.com".'),
            'CAA' => preg_match('/^(0|128) (issue|issuewild|iodef) "[^"]{0,255}"$/', $content) ?: $fail('Enter "flags tag \"value\"", e.g. 0 issue "letsencrypt.org".'),
            'TXT' => mb_strlen($content) <= 2048 && $content !== '' ?: $fail('TXT records can be at most 2048 characters.'),
            default => $fail('Unsupported record type.'),
        };
    }

    /** @return array<string, mixed> */
    public static function rules(string $type): array
    {
        return [
            'type' => ['required', Rule::in(self::TYPES)],
            'name' => ['required', 'string', 'max:253', 'regex:'.self::NAME],
            'content' => ['required', 'string', 'max:2048'],
            'ttl' => ['sometimes', 'integer', 'between:60,604800'],
            'priority' => [Rule::requiredIf(in_array($type, ['MX', 'SRV'], true)), 'nullable', 'integer', 'between:0,65535'],
        ];
    }

    public static function fail(string $msg): never
    {
        throw ApiException::make('validation.failed', $msg, 422, ['errors' => ['content' => [$msg]]]);
    }
}
