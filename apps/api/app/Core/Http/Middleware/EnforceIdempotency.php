<?php

declare(strict_types=1);

namespace App\Core\Http\Middleware;

use App\Core\Exceptions\ApiException;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Idempotency-Key support for money-moving and provisioning POSTs (route middleware `idempotent`).
 *
 * The first request with a key reserves it (unique row). A repeat with the same key and same body
 * replays the stored response; with a different body it gets 422; while the first is still running
 * it gets 409. Keys are scoped per authenticated principal and expire after nelsis.idempotency.ttl_hours.
 */
final class EnforceIdempotency
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) $request->headers->get('Idempotency-Key', '');
        if ($key === '') {
            throw ApiException::make('idempotency.key_required', 'This endpoint requires an Idempotency-Key header.', 428);
        }
        if (! preg_match('/^[A-Za-z0-9_-]{16,120}$/', $key)) {
            throw ApiException::make('idempotency.key_invalid', 'Idempotency-Key must be 16–120 URL-safe characters.', 422);
        }

        $user = $request->user();
        $scope = $user ? $user::class.':'.$user->getAuthIdentifier() : 'ip:'.$request->ip();
        $fingerprint = hash('sha256', $request->method().' '.$request->path().' '.$request->getContent());
        $now = now();

        $inserted = DB::table('idempotency_keys')->insertOrIgnore([
            'scope' => $scope, 'key' => $key, 'request_hash' => $fingerprint, 'status' => 'processing',
            'expires_at' => $now->copy()->addHours((int) config('nelsis.idempotency.ttl_hours', 24)),
            'created_at' => $now, 'updated_at' => $now,
        ]);

        if ($inserted === 0) {
            $row = DB::table('idempotency_keys')->where(['scope' => $scope, 'key' => $key])->first();
            if ($row->request_hash !== $fingerprint) {
                throw ApiException::make('idempotency.key_reused', 'This Idempotency-Key was used with a different request.', 422);
            }
            if ($row->status === 'processing') {
                throw ApiException::make('idempotency.in_progress', 'A request with this Idempotency-Key is still being processed.', 409);
            }

            return new JsonResponse(json_decode((string) $row->response_body, true), (int) $row->response_status, ['Idempotent-Replayed' => 'true']);
        }

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            DB::table('idempotency_keys')->where(['scope' => $scope, 'key' => $key])->delete(); // allow a clean retry

            throw $e;
        }

        if ($response->getStatusCode() >= 500) {
            DB::table('idempotency_keys')->where(['scope' => $scope, 'key' => $key])->delete();
        } else {
            DB::table('idempotency_keys')->where(['scope' => $scope, 'key' => $key])->update([
                'status' => 'completed', 'response_status' => $response->getStatusCode(),
                'response_body' => $response->getContent(), 'updated_at' => now(),
            ]);
        }

        return $response;
    }
}
