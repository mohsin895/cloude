<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Support\Models\SupportDepartment;
use Illuminate\Database\Seeder;

/** Departments only. SLA response targets are a business decision and are configured by staff. */
class SupportDepartmentsSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([['sales', 'Sales'], ['support', 'Technical support'], ['billing', 'Billing'], ['abuse', 'Abuse']] as $i => [$slug, $name]) {
            SupportDepartment::query()->updateOrCreate(['slug' => $slug], ['name' => $name, 'active' => true, 'sort' => $i]);
        }
    }
}
