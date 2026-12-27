<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Administration\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * Late-payment and renewal policy: staff values from settings (group "billing") over config defaults.
 *
 * @property-read int $renewal_lead_days days before the period ends that the renewal invoice is issued
 * @property-read int $due_days days an issued invoice has before it is due
 * @property-read int $grace_days days after the due date before services are suspended
 * @property-read int $terminate_after_days days a service stays suspended before termination is scheduled
 */
final class BillingPolicy
{
    public const KEYS = ['renewal_lead_days' => [0, 30], 'due_days' => [0, 60], 'grace_days' => [0, 60], 'terminate_after_days' => [1, 365]];

    public const LISTS = ['reminder_days_before', 'reminder_days_after'];

    /** @return array<string, int|list<int>> */
    public static function all(): array
    {
        $stored = Cache::remember('nelsis:billing-policy', 300, fn () => Setting::query()->where('group', 'billing')->pluck('value', 'key')->all());
        $out = [];
        foreach (array_keys(self::KEYS) as $k) {
            $out[$k] = (int) ($stored[$k] ?? config("nelsis.billing.{$k}"));
        }
        foreach (self::LISTS as $k) {
            $v = $stored[$k] ?? config("nelsis.billing.{$k}");
            $out[$k] = array_values(array_map('intval', is_array($v) ? $v : (json_decode((string) $v, true) ?: [])));
        }

        return $out;
    }

    public static function int(string $key): int
    {
        return (int) self::all()[$key];
    }

    /** @return list<int> */
    public static function list(string $key): array
    {
        $v = self::all()[$key];

        return is_array($v) ? $v : [];
    }

    public static function forget(): void
    {
        Cache::forget('nelsis:billing-policy');
    }
}
