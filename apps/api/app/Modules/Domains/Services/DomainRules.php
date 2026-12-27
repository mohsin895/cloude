<?php

declare(strict_types=1);

namespace App\Modules\Domains\Services;

use App\Core\Exceptions\ApiException;
use Carbon\CarbonImmutable;

/**
 * Registry and registrar rules we enforce before anything reaches a registrar. They are the common ICANN/RAA rules; each
 * TLD's own policy lives in tlds.registry_rules and the registrar still has the last word.
 */
final class DomainRules
{
    public const MAX_TERM_YEARS = 10;

    public const TRANSFER_LOCK_DAYS = 60;

    public static function hostname(string $h): bool
    {
        return (bool) preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$|^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+xn--[a-z0-9-]{1,59}$/', $h);
    }

    /**
     * @param  list<string>  $ns
     * @return list<string>
     */
    public static function nameservers(string $fqdn, array $ns): array
    {
        $ns = array_values(array_unique(array_map(fn ($n) => strtolower(rtrim(trim((string) $n), '.')), $ns)));
        if (count($ns) < 2 || count($ns) > 13) {
            throw ApiException::make('domain.nameservers_count', 'Enter between 2 and 13 name servers.', 422, ['errors' => ['nameservers' => ['Enter between 2 and 13 name servers.']]]);
        }
        foreach ($ns as $n) {
            if (! self::hostname($n)) {
                throw ApiException::make('domain.nameserver_invalid', "“{$n}” is not a valid name server host name.", 422, ['errors' => ['nameservers' => ["“{$n}” is not a valid host name."]]]);
            }
            if ($n === $fqdn || str_ends_with($n, '.'.$fqdn)) {
                throw ApiException::make('domain.nameserver_glue', "{$n} sits under {$fqdn} itself. Name servers inside the domain need glue records, which are set up by our team: open a support ticket.", 422, ['errors' => ['nameservers' => ["{$n} needs glue records."]]]);
            }
        }

        return $ns;
    }

    /** @param  array<string, mixed>  $c  @return array<string, mixed> */
    public static function contact(array $c): array
    {
        $e = [];
        foreach (['first_name' => 'First name', 'last_name' => 'Last name', 'email' => 'Email', 'phone' => 'Phone', 'line1' => 'Address', 'city' => 'City', 'postal_code' => 'Postal code', 'country_code' => 'Country'] as $k => $label) {
            if (trim((string) ($c[$k] ?? '')) === '') {
                $e[$k] = ["{$label} is required."];
            }
        }
        if (! isset($e['email']) && ! filter_var($c['email'], FILTER_VALIDATE_EMAIL)) {
            $e['email'] = ['Enter a valid email address. The registrar sends the ownership verification email there.'];
        }
        if (! isset($e['phone']) && ! preg_match('/^\+[1-9]\d{6,14}$/', preg_replace('/[\s().-]/', '', (string) $c['phone']) ?? '')) {
            $e['phone'] = ['Enter the phone number in international format, for example +8801712345678.'];
        }
        if (! isset($e['country_code']) && ! preg_match('/^[A-Za-z]{2}$/', (string) $c['country_code'])) {
            $e['country_code'] = ['Use a two-letter country code.'];
        }
        if ($e) {
            throw ApiException::make('validation.failed', 'The registrant contact is incomplete. Registries require accurate WHOIS data.', 422, ['errors' => $e]);
        }
        $c['phone'] = preg_replace('/[\s().-]/', '', (string) $c['phone']);
        $c['country_code'] = strtoupper((string) $c['country_code']);
        $c['email'] = strtolower(trim((string) $c['email']));

        return $c;
    }

    /** Whole years a renewal may add so the total term stays at or under 10 years (a part year left counts as a whole one). */
    public static function maxRenewYears(?CarbonImmutable $expires, int $tldMax): int
    {
        $remaining = $expires && $expires->isFuture() ? (int) ceil(now()->diffInDays($expires) / 365.25) : 0;

        return max(0, min($tldMax, self::MAX_TERM_YEARS - $remaining));
    }

    /** Why a domain cannot be sent to another registrar right now, or null. @param  object{registered_at:?string, status:string}  $d */
    public static function transferOutBlock(object $d, ?string $registrantChangedAt): ?string
    {
        if (! in_array($d->status, ['active', 'expiring'], true)) {
            return 'Only active domains can be transferred away.';
        }
        $since = $d->registered_at ? CarbonImmutable::parse($d->registered_at) : null;
        if ($since && $since->addDays(self::TRANSFER_LOCK_DAYS)->isFuture()) {
            return 'Domains cannot be transferred within '.self::TRANSFER_LOCK_DAYS.' days of registration or transfer in. Try again after '.$since->addDays(self::TRANSFER_LOCK_DAYS)->toDateString().'.';
        }
        $changed = $registrantChangedAt ? CarbonImmutable::parse($registrantChangedAt) : null;
        if ($changed && $changed->addDays(self::TRANSFER_LOCK_DAYS)->isFuture()) {
            return 'The registrant details changed recently; registries block transfers for '.self::TRANSFER_LOCK_DAYS.' days afterwards. Try again after '.$changed->addDays(self::TRANSFER_LOCK_DAYS)->toDateString().'.';
        }

        return null;
    }

    /** Split "Given Family" for registrars that want two fields. @return array{0:string,1:string} */
    public static function splitName(string $name): array
    {
        $name = trim((string) preg_replace('/\s+/', ' ', $name));
        $i = strrpos($name, ' ');

        return $i === false ? [$name, $name] : [substr($name, 0, $i), substr($name, $i + 1)];
    }
}
