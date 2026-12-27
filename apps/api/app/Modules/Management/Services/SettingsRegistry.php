<?php

declare(strict_types=1);

namespace App\Modules\Management\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Modules\Administration\Models\Setting;
use App\Modules\Identity\Models\StaffUser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

/**
 * The catalogue of system settings. Every value lives in the `settings` table; this class only says which keys exist,
 * what they mean, how they are validated and what the built-in default is. A key that is not listed here cannot be
 * written, and a value that is unset falls back to the default shown next to it in the console.
 *
 * Each key is read by real code (named in `used_by`), so changing it changes behaviour.
 */
final class SettingsRegistry
{
    /** @return array<string, array{label: string, description: string, keys: array<string, array<string, mixed>>}> */
    public static function definitions(): array
    {
        $i = fn (string $label, int $default, int $min, int $max, string $help, string $usedBy) => ['label' => $label, 'type' => 'int', 'default' => $default, 'min' => $min, 'max' => $max, 'help' => $help, 'used_by' => $usedBy];

        return [
            'site' => ['label' => 'Website & company', 'description' => 'What the public website and invoices show. Empty means “not shown”: nothing is invented.', 'keys' => [
                'name' => ['label' => 'Brand name', 'type' => 'string', 'default' => 'NELSIS CLOUD', 'max' => 80, 'used_by' => 'Public site config'],
                'legal_name' => ['label' => 'Legal name', 'type' => 'string', 'default' => 'Nelsis Limited', 'max' => 120, 'used_by' => 'Public site config'],
                'tagline' => ['label' => 'Tagline', 'type' => 'string', 'default' => 'Beyond Hosting. Complete Cloud Infrastructure.', 'max' => 160, 'used_by' => 'Public site config'],
                'support_email' => ['label' => 'Support email', 'type' => 'email', 'default' => null, 'used_by' => 'Public site config'],
                'support_phone' => ['label' => 'Support phone', 'type' => 'string', 'default' => null, 'max' => 40, 'used_by' => 'Public site config'],
                'support_hours' => ['label' => 'Support hours', 'type' => 'string', 'default' => null, 'max' => 120, 'used_by' => 'Public site config'],
                'address' => ['label' => 'Postal address', 'type' => 'text', 'default' => null, 'max' => 400, 'used_by' => 'Public site config'],
                'sla_uptime_target_percent' => ['label' => 'Uptime target (%)', 'type' => 'decimal', 'default' => null, 'min' => 90, 'max' => 100, 'help' => 'Leave empty until an SLA is approved.', 'used_by' => 'Public site config'],
                'sla_credit_policy' => ['label' => 'SLA credit policy', 'type' => 'text', 'default' => null, 'max' => 600, 'used_by' => 'Public site config'],
            ]],
            'billing' => ['label' => 'Billing policy', 'description' => 'Renewal, due dates and late-payment handling.', 'keys' => [
                'renewal_lead_days' => $i('Renewal invoice lead (days)', (int) config('nelsis.billing.renewal_lead_days', 14), 0, 30, 'Days before the period ends that the renewal invoice is issued.', 'Billing policy'),
                'due_days' => $i('Invoice due after (days)', (int) config('nelsis.billing.due_days', 7), 0, 60, 'Days an issued invoice has before it is due.', 'Billing policy'),
                'grace_days' => $i('Grace after due date (days)', (int) config('nelsis.billing.grace_days', 5), 0, 60, 'Days after the due date before services are suspended.', 'Billing policy'),
                'terminate_after_days' => $i('Terminate after suspension (days)', (int) config('nelsis.billing.terminate_after_days', 30), 1, 365, 'Days a service stays suspended before termination is scheduled.', 'Billing policy'),
            ]],
            'management' => ['label' => 'Dashboard & reporting', 'description' => 'Windows and thresholds used by the management dashboard and reports.', 'keys' => [
                'dashboard_days' => $i('Default dashboard period (days)', 30, 7, 365, 'Period for rates and counts when none is chosen.', 'Management dashboard'),
                'renewal_window_days' => $i('Domain renewal window (days)', 30, 1, 365, 'Domains expiring within this many days count as upcoming renewals.', 'Dashboard, domain renewals report'),
                'utilization_warn_percent' => $i('Utilization warning (%)', 80, 1, 100, 'Servers, hosting servers and capacity pools at or above this are flagged.', 'Dashboard, capacity report'),
                'churn_window_days' => $i('Churn window (days)', 30, 7, 365, 'Cancellations in this window are compared with subscriptions active at its start.', 'Dashboard churn'),
                'approval_default_expiry_hours' => $i('Approval request expiry (hours)', 72, 1, 720, 'Requests not decided in time expire and can no longer be approved.', 'Approval workflows'),
            ]],
            'security' => ['label' => 'Security center', 'description' => 'Thresholds the security center uses to raise attention.', 'keys' => [
                'failed_login_alert' => $i('Failed sign-ins per IP (24 h)', 10, 3, 1000, 'An IP with this many failed sign-ins in 24 hours is listed as suspicious.', 'Security center'),
                'staff_without_mfa_alert' => ['label' => 'Flag staff without MFA', 'type' => 'bool', 'default' => true, 'used_by' => 'Security center'],
            ]],
            'tracking' => ['label' => 'Analytics & advertising', 'description' => 'Public tag IDs for the website and the switch for server-side conversions. Nothing loads in a visitor’s browser without their consent, and secrets (API secrets, access tokens) are never stored here: they belong to the encrypted connections under Integrations.', 'keys' => [
                'enabled' => ['label' => 'Tracking enabled', 'type' => 'bool', 'default' => false, 'help' => 'Off by default. While off, no tag is loaded and no conversion is sent.', 'used_by' => 'Website consent manager, conversion outbox'],
                'gtm_id' => ['label' => 'Google Tag Manager container', 'type' => 'string', 'default' => null, 'max' => 20, 'pattern' => '/^GTM-[A-Z0-9]{4,10}$/', 'help' => 'Format GTM-XXXXXXX.', 'used_by' => 'Website tag loader'],
                'ga4_id' => ['label' => 'GA4 measurement ID', 'type' => 'string', 'default' => null, 'max' => 20, 'pattern' => '/^G-[A-Z0-9]{6,12}$/', 'help' => 'Format G-XXXXXXXXXX. Used by the browser tag and by the Measurement Protocol connection.', 'used_by' => 'Website tag loader, GA4 conversions'],
                'google_ads_id' => ['label' => 'Google Ads tag ID', 'type' => 'string', 'default' => null, 'max' => 20, 'pattern' => '/^AW-[0-9]{6,12}$/', 'help' => 'Format AW-123456789.', 'used_by' => 'Website tag loader'],
                'meta_pixel_id' => ['label' => 'Meta Pixel ID', 'type' => 'string', 'default' => null, 'max' => 20, 'pattern' => '/^[0-9]{8,20}$/', 'help' => 'Digits only. Used by the browser pixel and the Conversions API.', 'used_by' => 'Website tag loader, Meta conversions'],
                'meta_test_event_code' => ['label' => 'Meta test event code', 'type' => 'string', 'default' => null, 'max' => 20, 'pattern' => '/^TEST[A-Z0-9]{2,16}$/', 'help' => 'Sandbox connections send events with this code so they appear only in Events Manager’s test tab.', 'used_by' => 'Meta conversions'],
            ]],
            'integrations' => ['label' => 'Integrations & developer platform', 'description' => 'Health checks, alerts, webhook delivery and the limits applied to API keys.', 'keys' => [
                'health_interval_minutes' => $i('Health check every (minutes)', 5, 1, 1440, 'How often each enabled connection is checked.', 'Integration health monitor'),
                'failure_threshold' => $i('Failed checks before “down”', 3, 1, 20, 'Consecutive failed checks before a connection is marked down and an alert opens.', 'Integration health monitor'),
                'log_retention_days' => $i('Integration log retention (days)', 30, 1, 365, 'Older integration logs and health checks are deleted.', 'Integration log pruning'),
                'alert_emails' => ['label' => 'Alert recipients', 'type' => 'string', 'default' => null, 'max' => 500, 'help' => 'Comma-separated email addresses. Empty: staff who can manage integrations are emailed.', 'used_by' => 'Integration alerts'],
                'webhook_max_attempts' => $i('Webhook delivery attempts', 6, 1, 12, 'Attempts (with growing delays) before a delivery is marked failed.', 'Webhook engine'),
                'webhook_timeout_seconds' => $i('Webhook timeout (seconds)', 8, 2, 30, 'How long to wait for the receiver to answer.', 'Webhook engine'),
                'webhook_disable_after' => $i('Disable endpoint after failed deliveries', 10, 3, 100, 'An endpoint whose last deliveries all failed this many times in a row is switched off and its owner told.', 'Webhook engine'),
                'api_default_rate_limit' => $i('Default API rate limit (requests/min)', 60, 10, 6000, 'Applies to a key or OAuth token with no limit of its own.', 'Developer API'),
                'api_max_rate_limit' => $i('Highest limit a customer can give a key', 600, 10, 10000, 'Customers may lower a key’s limit but not exceed this.', 'Developer API'),
                'api_log_retention_days' => $i('API request log retention (days)', 30, 1, 365, 'Older API request logs are deleted.', 'API log pruning'),
                'sandbox_enabled' => ['label' => 'Developer sandbox', 'type' => 'bool', 'default' => true, 'help' => 'Allow sandbox API keys and the sandbox environment.', 'used_by' => 'Developer API'],
                'oauth_enabled' => ['label' => 'OAuth applications', 'type' => 'bool', 'default' => true, 'help' => 'Allow customers to register OAuth apps and authorise them.', 'used_by' => 'Developer API'],
            ]],
        ];
    }

    public function __construct(private readonly AuditLogger $audit) {}

    /** The current value (stored, else default). */
    public static function get(string $group, string $key): mixed
    {
        $def = self::definitions()[$group]['keys'][$key] ?? null;
        $stored = Cache::remember('nelsis:settings:'.$group, 300, fn () => Setting::query()->where('group', $group)->pluck('value', 'key')->all());
        $v = $stored[$key] ?? null;

        return $v === null ? ($def['default'] ?? null) : $v;
    }

    public static function int(string $group, string $key): int
    {
        return (int) self::get($group, $key);
    }

    /** @return list<array<string, mixed>> every group with its keys, the stored value and the default */
    public function all(): array
    {
        $out = [];
        foreach (self::definitions() as $group => $g) {
            $stored = Setting::query()->where('group', $group)->get()->keyBy('key');
            $keys = [];
            foreach ($g['keys'] as $key => $def) {
                $row = $stored->get($key);
                $keys[] = $def + ['key' => $key, 'value' => $row?->value, 'is_set' => $row !== null && $row->value !== null, 'updated_at' => $row?->updated_at?->toIso8601String()];
            }
            $out[] = ['group' => $group, 'label' => $g['label'], 'description' => $g['description'], 'keys' => $keys];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $values  key => value; null or '' resets to the default
     * @return list<string> the keys that changed
     */
    public function update(string $group, array $values, StaffUser $staff): array
    {
        $defs = self::definitions()[$group]['keys'] ?? throw ApiException::make('settings.unknown_group', 'Unknown settings group.', 404);
        $rules = [];
        foreach ($values as $key => $_) {
            $def = $defs[$key] ?? throw ApiException::make('validation.failed', "Unknown setting “{$key}”.", 422, ['errors' => [$key => ['Unknown setting.']]]);
            $r = ['nullable'];
            $r[] = match ($def['type']) {
                'int' => 'integer', 'decimal' => 'numeric', 'bool' => 'boolean', 'email' => 'email:rfc', default => 'string',
            };
            if (isset($def['min'])) {
                $r[] = 'min:'.$def['min'];
            }
            if (isset($def['max'])) {
                $r[] = 'max:'.$def['max'];
            }
            if (isset($def['pattern'])) {
                $r[] = 'regex:'.$def['pattern'];
            }
            $rules[$key] = $r;
        }
        $clean = Validator::make($values, $rules)->validate();
        $changed = [];
        foreach ($clean as $key => $value) {
            $value = ($value === '' || $value === null) ? null : match ($defs[$key]['type']) {
                'int' => (int) $value, 'decimal' => (string) $value, 'bool' => (bool) $value, default => (string) $value,
            };
            $row = Setting::query()->firstOrNew(['group' => $group, 'key' => $key]);
            if ($row->exists && $row->value === $value) {
                continue;
            }
            if ($value === null) {
                if ($row->exists) {
                    $row->delete();   // back to the built-in default
                    $changed[] = $key;
                }

                continue;
            }
            $row->forceFill(['value' => $value, 'is_secret' => false, 'updated_by' => $staff->id])->save();
            $changed[] = $key;
        }
        Cache::forget('nelsis:settings:'.$group);
        if ($group === 'billing') {
            Cache::forget('nelsis:billing-policy');
        }
        if ($changed !== []) {
            $this->audit->record('settings.changed', null, null, ['group' => $group, 'keys' => $changed], [], $staff);
        }

        return $changed;
    }
}
