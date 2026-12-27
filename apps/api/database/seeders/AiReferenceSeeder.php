<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Ai\Services\PromptManager;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Safe defaults only: conservative usage limits, execution policies (only the customer-confirmed ticket draft is on), and prompt v1.
 * No provider, model or credential is created: the assistant stays "unavailable" until an administrator configures and tests one.
 */
class AiReferenceSeeder extends Seeder
{
    public function run(): void
    {
        $limits = [
            ['global', '', 'month', null, null, '50.000000'],
            ['audience', 'customer', 'day', 3000, 3000000, null],
            ['audience', 'admin', 'day', 1500, 3000000, null],
            ['audience', 'infra', 'day', 1500, 3000000, null],
            // '*' = the limit applies to each organisation / person separately, so one customer cannot use up everybody's allowance.
            ['organization', '*', 'day', 150, 300000, null],
            ['actor', '*', 'day', 80, 150000, null],
        ];
        foreach ($limits as [$scope, $key, $period, $req, $tok, $cost]) {
            DB::table('ai_limits')->updateOrInsert(['scope' => $scope, 'scope_key' => $key, 'period' => $period], ['id' => strtolower((string) Str::ulid()), 'max_requests' => $req, 'max_tokens' => $tok, 'max_cost' => $cost, 'created_at' => now(), 'updated_at' => now()]);
        }
        $policies = [
            ['ticket.create', true, 'customer', null, 20],
            ['ticket.triage', true, 'staff', 'support.reply', 100],
            ['server.reboot', false, 'staff', 'services.manage', 5],
        ];
        foreach ($policies as [$action, $enabled, $approver, $perm, $cap]) {
            DB::table('ai_execution_policies')->updateOrInsert(['action' => $action], ['enabled' => $enabled, 'approver' => $approver, 'staff_permission' => $perm, 'max_per_day' => $cap, 'created_at' => now(), 'updated_at' => now()]);
        }
        $prompts = app(PromptManager::class);
        foreach (PromptManager::keys() as $key) {
            $prompts->active($key);
        }
    }
}
