<?php

declare(strict_types=1);

namespace App\Modules\Administration\Services;

use App\Modules\Administration\Models\Setting;

/**
 * Public site configuration (GET /public/site), stored in settings group "site" and edited by staff.
 * Unset values stay null/empty: the website hides what is not configured instead of inventing it.
 * In particular sla.uptime_target_percent stays null until an approved SLA sets it.
 */
final class SiteSettings
{
    /** @return array<string, mixed> */
    public function publicConfig(): array
    {
        $s = Setting::query()->where('group', 'site')->pluck('value', 'key')->all();
        $currencies = config('nelsis.money.enabled_currencies');

        return [
            'name' => $s['name'] ?? 'NELSIS CLOUD',
            'legal_name' => $s['legal_name'] ?? 'Nelsis Limited',
            'tagline' => $s['tagline'] ?? 'Beyond Hosting. Complete Cloud Infrastructure.',
            'support' => [
                'email' => $s['support_email'] ?? null,
                'phone' => $s['support_phone'] ?? null,
                'hours' => $s['support_hours'] ?? null,
            ],
            'address' => $s['address'] ?? null,
            'sla' => [
                'uptime_target_percent' => isset($s['sla_uptime_target_percent']) ? (float) $s['sla_uptime_target_percent'] : null,
                'credit_policy' => $s['sla_credit_policy'] ?? null,
            ],
            'currencies' => $currencies,
            'default_currency' => config('nelsis.money.default_currency'),
            'features' => [
                'ai_assistant' => $s['feature_ai_assistant'] ?? 'planned',
                'live_chat' => $s['feature_live_chat'] ?? 'planned',
                'api_access' => $s['feature_api_access'] ?? 'planned',
            ],
            'social' => $s['social'] ?? [],
        ];
    }
}
