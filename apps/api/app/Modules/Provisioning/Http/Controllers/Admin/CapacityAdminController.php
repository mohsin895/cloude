<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Http\Controllers\Admin;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Provisioning\Models\CapacityPool;
use App\Modules\Provisioning\Services\Availability;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Capacity pools per location, entered and confirmed by staff (source "manual"); a provider sync can
 * fill them later (source "provider"). Usage is always computed from live services, never typed in.
 */
final class CapacityAdminController
{
    public function __construct(private readonly Availability $availability) {}

    public function index(): JsonResponse
    {
        $pools = DB::table('capacity_pools as c')->join('locations as l', 'l.id', '=', 'c.location_id')
            ->orderBy('l.sort')->orderBy('c.resource')->get(['c.*', 'l.code as location_code', 'l.city']);

        return ApiResponse::ok($pools->map(function ($p) {
            $usage = $this->availability->poolUsage($p);
            $plans = DB::table('plan_resource_requirements as r')->join('plans as pl', 'pl.id', '=', 'r.plan_id')->join('products as pr', 'pr.id', '=', 'pl.product_id')
                ->join('plan_locations as loc', fn ($j) => $j->on('loc.plan_id', '=', 'pl.id')->where('loc.location_id', '=', $p->location_id))
                ->where('r.resource', $p->resource)->orderBy('pr.name')->orderBy('pl.sort')->get(['pl.id', 'pl.name', 'pr.name as product', 'r.units']);

            return (array) $p + $usage + [
                'stale' => $p->verified_at === null || now()->diffInDays($p->verified_at, true) > 30,
                'plans' => $plans->map(fn ($x) => ['id' => $x->id, 'name' => "{$x->product} — {$x->name}", 'units' => (int) $x->units, 'free_instances' => intdiv($usage['free'], max(1, (int) $x->units))]),
            ];
        }), [
            'locations' => DB::table('locations')->orderBy('sort')->get(['id', 'code', 'city', 'status']),
            'resources' => DB::table('plan_resource_requirements')->distinct()->orderBy('resource')->pluck('resource'),
        ]);
    }

    public function save(Request $request, ?string $pool = null): JsonResponse
    {
        $model = $pool ? CapacityPool::query()->findOrFail($pool) : new CapacityPool;
        $data = $request->validate([
            'location_id' => [$model->exists ? 'prohibited' : 'required', 'string', 'exists:locations,id'],
            'resource' => [$model->exists ? 'prohibited' : 'required', 'string', 'max:60', 'regex:/^[a-z0-9_:.-]+$/',
                Rule::unique('capacity_pools', 'resource')->where('location_id', $model->location_id ?? $request->input('location_id'))],
            'label' => ['required', 'string', 'max:120'],
            'total_units' => ['required', 'integer', 'min:0', 'max:100000000'],
            'reserved_units' => ['required', 'integer', 'min:0', 'lte:total_units'],
            'notes' => ['nullable', 'string', 'max:500'],
            'confirm' => ['accepted'], // staff confirm the figure comes from inventory or the provider, not an estimate
        ], ['confirm.accepted' => 'Confirm that these figures come from your inventory or the provider.']);
        unset($data['confirm']);
        if ($model->exists && $model->source === 'provider') {
            throw ApiException::make('capacity.provider_managed', 'This pool is kept in sync by the provider integration.', 409);
        }
        $model->fill(array_merge($data, ['source' => 'manual', 'verified_at' => now(), 'updated_by' => $request->user()?->getKey()]))->save();
        $usage = $this->availability->poolUsage($model);
        $warning = $usage['used'] > $model->total_units - $model->reserved_units
            ? "Live services already use {$usage['used']} units, more than the {$model->total_units} − {$model->reserved_units} available. New orders for plans using this pool will be refused."
            : null;

        $meta = $warning ? ['warning' => $warning] : [];

        return $pool ? ApiResponse::ok($model->toArray() + $usage, $meta) : ApiResponse::created($model->toArray() + $usage, $meta);
    }

    public function delete(string $pool): JsonResponse
    {
        CapacityPool::query()->findOrFail($pool)->delete();

        return ApiResponse::noContent();
    }
}
