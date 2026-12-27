<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use App\Core\Database\AuthModel;
use App\Modules\Identity\Models\MfaRecoveryCode;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * TOTP (RFC 6238) multi-factor authentication with single-use recovery codes.
 * The shared secret is stored encrypted (Eloquent `encrypted` cast); recovery codes are stored hashed.
 */
final class MfaService
{
    private const WINDOW = 1; // accept ±30 s clock drift

    public function __construct(private readonly Google2FA $google2fa) {}

    public function newSecret(): string
    {
        return $this->google2fa->generateSecretKey(32);
    }

    public function otpauthUrl(string $email, string $secret): string
    {
        return $this->google2fa->getQRCodeUrl((string) config('app.name', 'NELSIS CLOUD'), $email, $secret);
    }

    /** Verifies a code and refuses reuse of the same (or an older) time step. */
    public function verify(AuthModel $user, string $secret, string $code): bool
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (! preg_match('/^\d{6}$/', $code)) {
            return false;
        }
        $key = 'mfa:last-step:'.$user->getMorphClass().':'.$user->getKey();
        $last = Cache::get($key);
        $step = $this->google2fa->verifyKeyNewer($secret, $code, is_int($last) ? $last : null, self::WINDOW);
        if ($step === false) {
            return false;
        }
        Cache::put($key, $step === true ? $this->google2fa->getTimestamp() : $step, now()->addMinutes(5));

        return true;
    }

    /** @return list<string> plain codes, shown to the user exactly once */
    public function regenerateRecoveryCodes(AuthModel $user, int $count = 8): array
    {
        MfaRecoveryCode::query()->where(['owner_type' => $user->getMorphClass(), 'owner_id' => $user->getKey()])->delete();
        $codes = [];
        for ($i = 0; $i < $count; $i++) {
            $code = self::randomCode();
            $codes[] = $code;
            MfaRecoveryCode::query()->create([
                'owner_type' => $user->getMorphClass(), 'owner_id' => $user->getKey(), 'code_hash' => self::codeHash($code),
            ]);
        }

        return $codes;
    }

    private static function randomCode(): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $out = '';
        for ($i = 0; $i < 10; $i++) {
            $out .= $alphabet[random_int(0, 35)];
        }

        return substr($out, 0, 5).'-'.substr($out, 5);
    }

    public function consumeRecoveryCode(AuthModel $user, string $code): bool
    {
        $affected = MfaRecoveryCode::query()
            ->where(['owner_type' => $user->getMorphClass(), 'owner_id' => $user->getKey()])
            ->where('code_hash', self::codeHash($code))
            ->whereNull('used_at')
            ->update(['used_at' => now()]);

        return $affected === 1;
    }

    public function remainingRecoveryCodes(AuthModel $user): int
    {
        return MfaRecoveryCode::query()->where(['owner_type' => $user->getMorphClass(), 'owner_id' => $user->getKey()])->whereNull('used_at')->count();
    }

    /**
     * Keyed hash: a leaked database alone cannot be used to test guesses offline. Codes carry ~51 bits
     * of entropy (10 characters from a 36-symbol alphabet) and are single-use.
     */
    public static function codeHash(string $code): string
    {
        $normalised = Str::lower(preg_replace('/[^a-z0-9]/i', '', $code) ?? '');

        return hash_hmac('sha256', 'recovery|'.$normalised, (string) config('app.key'));
    }

    public function clear(AuthModel $user): void
    {
        MfaRecoveryCode::query()->where(['owner_type' => $user->getMorphClass(), 'owner_id' => $user->getKey()])->delete();
        $user->forceFill(['mfa_secret' => null, 'mfa_enabled_at' => null])->save();
    }
}
