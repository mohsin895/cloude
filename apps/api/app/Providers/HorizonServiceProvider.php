<?php

declare(strict_types=1);

namespace App\Providers;

use App\Modules\Identity\Models\StaffUser;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    public function boot(): void
    {
        parent::boot();
        Horizon::night();
    }

    /**
     * The Horizon dashboard is staff-only. In non-local environments it requires an authenticated staff
     * session holding the `system.horizon` permission.
     */
    protected function gate(): void
    {
        Gate::define('viewHorizon', function ($user = null): bool {
            $staff = auth('staff')->user();

            return $staff instanceof StaffUser && $staff->hasPermission('system.horizon');
        });
    }
}
