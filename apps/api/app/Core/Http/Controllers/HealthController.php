<?php

declare(strict_types=1);

namespace App\Core\Http\Controllers;

use App\Core\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/** Readiness probe. Reports dependency status without leaking hostnames or credentials. */
final class HealthController
{
    public function __invoke(): JsonResponse
    {
        $checks = [
            'database' => $this->check(fn () => DB::select('select 1')),
            'redis' => $this->check(fn () => config('database.redis.client') && Redis::connection()->ping()),
        ];
        $ok = ! in_array(false, array_column($checks, 'ok'), true);

        return ApiResponse::ok(['status' => $ok ? 'ok' : 'degraded', 'checks' => $checks], status: $ok ? 200 : 503);
    }

    /** @return array{ok:bool, ms:float} */
    private function check(callable $probe): array
    {
        $start = hrtime(true);
        try {
            $probe();
            $ok = true;
        } catch (\Throwable) {
            $ok = false;
        }

        return ['ok' => $ok, 'ms' => round((hrtime(true) - $start) / 1e6, 1)];
    }
}
