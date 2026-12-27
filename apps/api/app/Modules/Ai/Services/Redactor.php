<?php

declare(strict_types=1);

namespace App\Modules\Ai\Services;

/**
 * Removes secrets before text reaches a model provider, a log or the AI tables: private keys, API keys and bearer tokens,
 * password/secret assignments, and payment card numbers (Luhn-checked). With $pii the text also loses e-mail addresses and
 * phone numbers, which infrastructure and analytics prompts never need.
 */
final class Redactor
{
    /** @return array{0: string, 1: int} the cleaned text and how many pieces were removed */
    public function clean(string $text, bool $pii = false): array
    {
        $n = 0;
        $sub = function (string $pattern, string $label) use (&$text, &$n): void {
            $text = (string) preg_replace_callback($pattern, function () use ($label, &$n) {
                $n++;

                return "[{$label} removed]";
            }, $text);
        };
        $sub('/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?(-----END [A-Z ]*PRIVATE KEY-----|\z)/s', 'private key');
        $sub('/\b(sk|pk|rk)-[A-Za-z0-9_\-]{16,}\b/', 'key');
        $sub('/\b(ghp|gho|ghs|github_pat)_[A-Za-z0-9_]{20,}\b/', 'token');
        $sub('/\bAKIA[0-9A-Z]{16}\b/', 'key');
        $sub('/\beyJ[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}\b/', 'token');
        $sub('/\bBearer\s+[A-Za-z0-9._~+\/=\-]{16,}/i', 'token');
        $sub('/\b\d{1,10}\|[A-Za-z0-9]{30,}\b/', 'token');   // Laravel Sanctum style
        $text = (string) preg_replace_callback('/(?<![A-Za-z0-9])([A-Za-z0-9_.-]*?(?:api[_-]?key|secret|token|passwd|password|pwd|authorization)[A-Za-z0-9_.-]*)(\s*["\']?\s*[:=]\s*["\']?)([^\s"\',;]{4,})/i', function ($m) use (&$n) {
            $n++;

            return $m[1].$m[2].'[secret removed]';
        }, $text);
        $text = (string) preg_replace_callback('/\b(?:\d[ \-]?){13,19}\b/', function ($m) use (&$n) {
            $digits = (string) preg_replace('/\D/', '', $m[0]);
            if (strlen($digits) < 13 || strlen($digits) > 19 || ! $this->luhn($digits)) {
                return $m[0];
            }
            $n++;

            return '[card number removed]';
        }, $text);
        if ($pii) {
            $sub('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', 'email');
            $sub('/(?<!\w)\+?\d[\d\s().\-]{8,}\d(?!\w)/', 'phone');
        }

        return [$text, $n];
    }

    private function luhn(string $digits): bool
    {
        $sum = 0;
        $alt = false;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $d = (int) $digits[$i];
            if ($alt) {
                $d *= 2;
                $d -= $d > 9 ? 9 : 0;
            }
            $sum += $d;
            $alt = ! $alt;
        }

        return $sum % 10 === 0;
    }

    /** Clean every string inside a structure (tool results). @param array<mixed> $data @return array<mixed> */
    public function cleanTree(array $data, bool $pii = false): array
    {
        array_walk_recursive($data, function (&$v) use ($pii) {
            if (is_string($v)) {
                $v = $this->clean($v, $pii)[0];
            }
        });

        return $data;
    }
}
