<?php

declare(strict_types=1);

namespace App\Core\Http;

use App\Core\Support\Time\TimePresenter;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * Success envelope used by every endpoint:
 *
 *   { "data": <object|array>, "meta": { "generated_at": "...Z", "timezone": "Asia/Dhaka", ...extra } }
 *
 * Paginated lists add meta.pagination {page, per_page, total, last_page}. Errors never use this class:
 * they are RFC 9457 problem documents (see ProblemRenderer).
 */
final class ApiResponse
{
    /** @param array<string, mixed> $meta */
    public static function ok(mixed $data, array $meta = [], int $status = 200, array $headers = []): JsonResponse
    {
        if ($data instanceof LengthAwarePaginator) {
            $meta['pagination'] = [
                'page' => $data->currentPage(),
                'per_page' => $data->perPage(),
                'total' => $data->total(),
                'last_page' => $data->lastPage(),
            ];
            $data = $data->items();
        }
        if ($data instanceof JsonResource) { // includes ResourceCollection
            $data = $data->resolve(request());
        }

        return new JsonResponse([
            'data' => $data,
            'meta' => self::meta($meta),
        ], $status, $headers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** @param array<string, mixed> $meta */
    public static function created(mixed $data, array $meta = [], ?string $location = null): JsonResponse
    {
        return self::ok($data, $meta, 201, $location ? ['Location' => $location] : []);
    }

    /** @param array<string, mixed> $meta */
    public static function accepted(mixed $data, array $meta = []): JsonResponse
    {
        return self::ok($data, $meta, 202);
    }

    public static function noContent(): JsonResponse
    {
        return new JsonResponse(null, 204);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    /**
     * True while the local demo seed is loaded (settings system.demo_data) or NELSIS_DEMO_DATA is set.
     * Never true in production, whatever the data says.
     */
    public static function demoDataLoaded(): bool
    {
        if (app()->isProduction()) {
            return false;
        }

        return once(function (): bool {
            if (config('nelsis.demo_data', false)) {
                return true;
            }
            try {
                return DB::table('settings')->where(['group' => 'system', 'key' => 'demo_data'])->value('value') === 'true';
            } catch (\Throwable) {
                return false;
            }
        });
    }

    public static function meta(array $extra = []): array
    {
        $meta = [
            'generated_at' => TimePresenter::utc(),
            'timezone' => app(TimePresenter::class)->timezone(),
        ];
        if (self::demoDataLoaded()) {
            $meta['demo'] = true;
        }

        return array_merge($meta, $extra);
    }
}
