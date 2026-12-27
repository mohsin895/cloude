<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Services;

/**
 * Keeps secrets and payment data out of logs. Anything that goes into an integration log, an API log or an error message is
 * passed through here first: values under secret-looking keys are masked, long digit runs (card numbers) are masked, and
 * known secret values are scrubbed out of free text such as exception messages.
 */
final class SecretRedactor
{
    public const MASK = '[redacted]';

    private const KEY = '/(secret|token|password|passwd|authorization|api[-_]?key|apikey|private|signature|credential|cookie|card|cvv|cvc|pan|iban|account_number|routing|pin|otp|bearer|license)/i';

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function array(array $data, int $depth = 0): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::KEY, $key) === 1) {
                $out[$key] = self::MASK;
            } elseif (is_array($value)) {
                $out[$key] = $depth > 6 ? self::MASK : self::array($value, $depth + 1);
            } elseif (is_string($value)) {
                $out[$key] = self::text($value);
            } else {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /** @param  list<string>  $known  secret values to remove wherever they appear */
    public static function text(string $text, array $known = []): string
    {
        foreach ($known as $secret) {
            if (strlen($secret) >= 6) {
                $text = str_replace([$secret, rawurlencode($secret), urlencode($secret)], self::MASK, $text);
            }
        }
        // card-like digit runs (13–19 digits, optionally spaced or dashed) and bearer/basic headers
        $text = preg_replace('/\b(?:\d[ -]?){13,19}\b/', self::MASK, $text) ?? $text;
        $text = preg_replace('/\b(Bearer|Basic|App)\s+[A-Za-z0-9._~+\/=-]{8,}/i', '$1 '.self::MASK, $text) ?? $text;
        $text = preg_replace('/\b(sk|pk|rk|whsec|ncl_api|ncl_sbx|ncl_oat|ncl_ort|xox[bp])[-_][A-Za-z0-9_-]{8,}/', self::MASK, $text) ?? $text;
        $text = preg_replace('/([?&](?:api[-_]?key|key|token|secret|password|access_token|sig|signature)=)[^&\s]+/i', '$1'.self::MASK, $text) ?? $text;

        return $text;
    }

    /**
     * @param  array<array-key, mixed>  $credentials
     * @return list<string> every secret scalar inside a credentials array, for scrubbing
     */
    public static function valuesOf(array $credentials): array
    {
        $values = [];
        array_walk_recursive($credentials, function ($v) use (&$values) {
            if (is_string($v) && strlen($v) >= 6) {
                $values[] = $v;
            }
        });

        return $values;
    }
}
