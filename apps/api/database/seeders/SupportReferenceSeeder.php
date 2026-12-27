<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Status\Models\StatusComponent;
use App\Modules\Support\Models\SupportCategory;
use App\Modules\Support\Models\SupportDepartment;
use Illuminate\Database\Seeder;

/**
 * Structural defaults for the support centre and status page, safe in every environment: ticket categories per
 * department and the status page's component list (one per product area). Staff can rename, add and hide them.
 * SLA targets are NOT seeded: they are a business commitment that Nelsis Limited sets.
 */
class SupportReferenceSeeder extends Seeder
{
    public function run(): void
    {
        $cats = [
            'support' => ['hosting' => 'Web hosting', 'vps' => 'VPS and cloud servers', 'gpu' => 'GPU servers', 'domains' => 'Domains and DNS', 'email' => 'Email', 'other-technical' => 'Something else'],
            'billing' => ['invoices' => 'Invoices and payments', 'refunds' => 'Refunds', 'renewals' => 'Renewals and cancellations'],
            'sales' => ['pre-sales' => 'Choosing a plan', 'custom-quote' => 'Custom quote'],
            'abuse' => ['abuse-report' => 'Report abuse', 'abuse-response' => 'Respond to an abuse notice'],
        ];
        foreach ($cats as $dept => $items) {
            $d = SupportDepartment::query()->where('slug', $dept)->first();
            if (! $d) {
                continue;
            }
            $i = 0;
            foreach ($items as $slug => $name) {
                SupportCategory::query()->updateOrCreate(['slug' => $slug], ['department_id' => $d->id, 'name' => $name, 'active' => true, 'sort' => $i++]);
            }
        }

        $components = [['website', 'Website and customer portal', 'Platform'], ['api', 'API', 'Platform'], ['billing', 'Billing and payments', 'Platform'],
            ['hosting', 'Web hosting', 'Services'], ['compute', 'VPS and GPU servers', 'Services'], ['domains', 'Domains and DNS', 'Services'], ['email', 'Email services', 'Services']];
        foreach ($components as $i => [$slug, $name, $group]) {
            StatusComponent::query()->updateOrCreate(['slug' => $slug], ['name' => $name, 'group_name' => $group, 'sort' => $i, 'visible' => true]);
        }
    }
}
