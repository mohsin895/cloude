<?php

declare(strict_types=1);

namespace App\Modules\Compute\Services;

/** Input checks shared by cart validation and the APIs. */
final class ComputeValidation
{
    public static function hostname(string $h): bool
    {
        return (bool) preg_match('/^(?=.{1,63}$)[a-z0-9]([a-z0-9-]*[a-z0-9])?$/', $h);
    }

    /** @return array{algorithm: string, fingerprint: string, public_key: string}|null */
    public static function sshKey(string $key): ?array
    {
        $key = trim($key);
        if (preg_match('/[\r\n]/', $key)) {
            return null; // one key per entry: a pasted list would smuggle extra keys into the server
        }
        $key = trim(preg_replace('/\s+/', ' ', $key) ?? '');
        if (! preg_match('/^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(?:256|384|521)|sk-ssh-ed25519@openssh\.com) ([A-Za-z0-9+\/=]+)(?: [^\r\n]{0,80})?$/', $key, $m)) {
            return null;
        }
        $raw = base64_decode($m[2], true);
        if ($raw === false || strlen($raw) < 20 || strlen($raw) > 2048) {
            return null;
        }
        // The blob must start with its own algorithm name, otherwise it is not an SSH public key.
        $len = unpack('N', substr($raw, 0, 4))[1] ?? 0;
        if (substr($raw, 4, $len) !== $m[1]) {
            return null;
        }
        if ($m[1] === 'ssh-rsa') {
            $bits = self::rsaBits($raw);
            if ($bits !== null && $bits < 2048) {
                return null;
            }
        }

        return ['algorithm' => $m[1], 'fingerprint' => 'SHA256:'.rtrim(base64_encode(hash('sha256', $raw, true)), '='), 'public_key' => $m[1].' '.$m[2]];
    }

    private static function rsaBits(string $raw): ?int
    {
        $o = 4 + (unpack('N', substr($raw, 0, 4))[1] ?? 0);
        $eLen = unpack('N', substr($raw, $o, 4))[1] ?? 0;
        $o += 4 + $eLen;
        $nLen = unpack('N', substr($raw, $o, 4))[1] ?? 0;
        $n = substr($raw, $o + 4, $nLen);
        if ($n === '') {
            return null;
        }
        $n = ltrim($n, "\0");

        return strlen($n) * 8;
    }
}
