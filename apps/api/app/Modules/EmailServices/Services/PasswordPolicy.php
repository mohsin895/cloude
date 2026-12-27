<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Services;

use App\Core\Exceptions\ApiException;

/** Mailbox password rules. The server never generates, shows or stores a mailbox password: the customer chooses it, it goes to the platform and is forgotten. */
final class PasswordPolicy
{
    private const COMMON = ['password', 'passw0rd', 'qwerty', 'letmein', 'welcome', 'admin', 'iloveyou', 'changeme', '123456', 'abc123', 'monkey', 'dragon'];

    public static function assertValid(string $password, string $localPart): void
    {
        $min = (int) config('nelsis.email.password_min_length', 12);
        $errors = [];
        if (mb_strlen($password) < $min) {
            $errors[] = "Use at least {$min} characters.";
        }
        if (mb_strlen($password) > 128) {
            $errors[] = 'Use at most 128 characters.';
        }
        $classes = (preg_match('/[a-z]/', $password) ? 1 : 0) + (preg_match('/[A-Z]/', $password) ? 1 : 0) + (preg_match('/\d/', $password) ? 1 : 0) + (preg_match('/[^a-zA-Z0-9]/', $password) ? 1 : 0);
        if ($classes < 3) {
            $errors[] = 'Mix at least three of: lower case, upper case, digits and symbols.';
        }
        $lower = strtolower($password);
        if ($localPart !== '' && strlen($localPart) >= 3 && str_contains($lower, strtolower($localPart))) {
            $errors[] = 'The password must not contain the mailbox name.';
        }
        foreach (self::COMMON as $c) {
            if (str_contains($lower, $c)) {
                $errors[] = 'The password contains a very common word.';
                break;
            }
        }
        if (preg_match('/(.)\1{3,}/', $password)) {
            $errors[] = 'Avoid repeating the same character four times or more.';
        }
        if ($errors !== []) {
            throw ApiException::make('validation.failed', 'This password is not strong enough.', 422, ['errors' => ['password' => $errors]]);
        }
    }
}
