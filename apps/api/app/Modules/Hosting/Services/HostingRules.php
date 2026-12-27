<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Services;

use App\Core\Exceptions\ApiException;
use Closure;

/**
 * Validation for values that are sent on to a control panel. Everything is checked against a narrow
 * pattern here; nothing customer-supplied reaches a panel unvalidated, and nothing is ever run as a
 * shell command (panel CLI bridges get argument lists).
 */
final class HostingRules
{
    public const DNS_TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT'];

    private const LABEL = '[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?';

    /** @return list<mixed> */
    public static function password(): array
    {
        return ['required', 'string', 'min:12', 'max:64', 'regex:/^[\x21-\x7E]+$/'];
    }

    /** @return list<mixed> */
    public static function dbSuffix(): array
    {
        return ['required', 'string', 'regex:/^[a-z0-9_]{1,16}$/'];
    }

    /** @return list<mixed> */
    public static function ftpLogin(): array
    {
        return ['required', 'string', 'regex:/^[a-z0-9][a-z0-9._-]{0,31}$/'];
    }

    /** @return list<mixed> */
    public static function directory(): array
    {
        return ['nullable', 'string', 'max:200', 'regex:/^[A-Za-z0-9._-]+(\/[A-Za-z0-9._-]+)*$/', 'not_regex:/(^|\/)\.\.(\/|$)/'];
    }

    /** @return list<mixed> */
    public static function domain(): array
    {
        return ['required', 'string', 'max:253', 'regex:/^('.self::LABEL.'\.)+[a-z]{2,63}$/'];
    }

    /** @return list<mixed> */
    public static function packageName(): array
    {
        return ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9 _.@-]{0,119}$/'];
    }

    /** The domain must be the account's primary domain or a subdomain of it. */
    public static function ownDomain(string $domain, string $primary): string
    {
        $domain = strtolower(rtrim($domain, '.'));
        $primary = strtolower($primary);
        if ($domain !== $primary && ! str_ends_with($domain, '.'.$primary)) {
            throw ApiException::make('hosting.domain', "Use {$primary} or one of its subdomains.", 422, ['errors' => ['domain' => ["Use {$primary} or one of its subdomains."]]]);
        }

        return $domain;
    }

    /** @return array<string, mixed> */
    public static function dnsRecord(): array
    {
        return [
            'type' => ['required', 'in:'.implode(',', self::DNS_TYPES)],
            'name' => ['required', 'string', 'max:253', 'regex:/^(@|(\*\.)?('.self::LABEL.'\.)*'.self::LABEL.')$/i'],
            'value' => ['required', 'string', 'max:255', self::dnsValue()],
            'ttl' => ['nullable', 'integer', 'min:300', 'max:86400'],
            'priority' => ['nullable', 'required_if:type,MX', 'integer', 'min:0', 'max:65535'],
        ];
    }

    private static function dnsValue(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            $type = strtoupper((string) request()->input('type'));
            $v = (string) $value;
            $ok = match ($type) {
                'A' => (bool) filter_var($v, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4),
                'AAAA' => (bool) filter_var($v, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6),
                'CNAME', 'MX' => (bool) preg_match('/^('.self::LABEL.'\.)+[a-z]{2,63}\.?$/i', $v),
                'TXT' => (bool) preg_match('/^[\x20-\x7E]{1,255}$/', $v) && ! str_contains($v, '"'),
                default => false,
            };
            if (! $ok) {
                $fail(match ($type) {
                    'A' => 'Enter an IPv4 address.', 'AAAA' => 'Enter an IPv6 address.', 'CNAME', 'MX' => 'Enter a host name, e.g. mail.example.com.',
                    default => 'Use printable characters, no double quotes, at most 255.',
                });
            }
        };
    }

    /** Checks a PEM certificate and key belong together, cover the domain and are currently valid. */
    public static function certificate(string $domain, string $cert, string $key): void
    {
        $x509 = @openssl_x509_read($cert);
        if ($x509 === false) {
            throw ApiException::make('hosting.ssl_cert', 'The certificate is not a valid PEM certificate.', 422, ['errors' => ['certificate' => ['The certificate is not a valid PEM certificate.']]]);
        }
        if (! @openssl_x509_check_private_key($x509, $key)) {
            throw ApiException::make('hosting.ssl_key', 'The private key does not match the certificate.', 422, ['errors' => ['private_key' => ['The private key does not match the certificate.']]]);
        }
        $info = openssl_x509_parse($x509) ?: [];
        if (($info['validTo_time_t'] ?? 0) < time()) {
            throw ApiException::make('hosting.ssl_expired', 'The certificate has expired.', 422, ['errors' => ['certificate' => ['The certificate has expired.']]]);
        }
        $names = [strtolower((string) ($info['subject']['CN'] ?? ''))];
        foreach (explode(',', (string) ($info['extensions']['subjectAltName'] ?? '')) as $san) {
            $san = trim($san);
            if (str_starts_with($san, 'DNS:')) {
                $names[] = strtolower(substr($san, 4));
            }
        }
        $covered = collect($names)->contains(fn ($n) => $n === $domain || (str_starts_with($n, '*.') && substr($domain, strpos($domain, '.') + 1) === substr($n, 2)));
        if (! $covered) {
            throw ApiException::make('hosting.ssl_name', "The certificate does not cover {$domain}.", 422, ['errors' => ['certificate' => ["The certificate does not cover {$domain}."]]]);
        }
    }
}
