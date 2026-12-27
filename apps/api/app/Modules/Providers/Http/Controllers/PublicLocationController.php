<?php

declare(strict_types=1);

namespace App\Modules\Providers\Http\Controllers;

use App\Core\Http\ApiResponse;
use App\Modules\Providers\Models\Location;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/** Locations shown on the website map. `products` lists categories with an active plan mapped there. */
final class PublicLocationController
{
    public function __invoke(): JsonResponse
    {
        $products = DB::table('plan_provider_mappings as m')
            ->join('plans', 'plans.id', '=', 'm.plan_id')
            ->join('products', 'products.id', '=', 'plans.product_id')
            ->where('m.active', true)->where('plans.status', 'active')->where('products.status', 'active')
            ->whereNotNull('m.location_id')
            ->select('m.location_id', 'products.slug')->distinct()->get()
            ->groupBy('location_id')->map(fn ($rows) => $rows->pluck('slug')->sort()->values()->all());

        $countries = DB::table('countries')->pluck('name', 'code');

        return ApiResponse::ok(Location::query()->whereIn('status', ['live', 'coming_soon'])->orderBy('sort')->orderBy('city')->get()
            ->map(fn (Location $l) => [
                'code' => $l->code,
                'city' => $l->city,
                'country' => $countries[$l->country_code] ?? $l->country_code,
                'country_code' => $l->country_code,
                'region' => $l->region,
                'lat' => (float) $l->lat,
                'lon' => (float) $l->lon,
                'products' => $products[$l->id] ?? [],
                'status' => $l->status,
            ])->values());
    }
}
