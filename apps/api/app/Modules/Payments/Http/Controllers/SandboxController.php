<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Core\Support\Money\MoneyMath;
use App\Modules\Payments\Gateways\SandboxGateway;
use App\Modules\Payments\Jobs\DeliverSandboxNotification;
use App\Modules\Payments\Models\SandboxPaymentSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The sandbox "provider": its test payment page reads and completes sessions here. Every route 404s
 * unless the sandbox is enabled (local/testing only). Completing a session does not touch the order:
 * like a real provider it sends a signed notification, and the customer's return triggers a query.
 */
final class SandboxController
{
    public function show(string $token): JsonResponse
    {
        $s = $this->session($token);
        $order = DB::table('payments as p')->join('orders as o', 'o.id', '=', 'p.order_id')->where('p.id', $s->payment_id)->first(['o.number', 'p.reference']);

        return ApiResponse::ok(['token' => $s->token, 'status' => $s->status, 'currency' => $s->currency, 'amount_minor' => MoneyMath::toMinor($s->amount),
            'order_number' => $order?->number, 'reference' => $order?->reference, 'return_url' => $s->return_url, 'sandbox' => true]);
    }

    public function complete(Request $request, string $token): JsonResponse
    {
        $data = $request->validate(['outcome' => ['required', Rule::in(['approve', 'decline', 'cancel'])]]);
        $s = DB::transaction(function () use ($token, $data) {
            $s = SandboxPaymentSession::query()->whereKey($this->session($token)->token)->lockForUpdate()->firstOrFail();
            if ($s->status !== 'open') {
                throw ApiException::make('sandbox.closed', 'This test payment has already been completed.', 409);
            }
            $s->forceFill([
                'status' => ['approve' => 'approved', 'decline' => 'declined', 'cancel' => 'cancelled'][$data['outcome']],
                'txn_id' => $data['outcome'] === 'approve' ? 'SBX-'.strtoupper(Str::random(12)) : null,
            ])->save();

            return $s;
        });
        if ($s->status !== 'cancelled') {
            DeliverSandboxNotification::dispatch($s->token)->afterCommit();
        }
        $sep = str_contains($s->return_url, '?') ? '&' : '?';

        return ApiResponse::ok(['status' => $s->status, 'redirect' => $s->return_url.($s->status === 'cancelled' ? $sep.'cancelled=1' : '')]);
    }

    private function session(string $token): SandboxPaymentSession
    {
        if (! SandboxGateway::enabled()) {
            throw ApiException::make('not_found', 'Not found.', 404);
        }
        $s = preg_match('/^[A-Za-z0-9]{40}$/', $token) ? SandboxPaymentSession::query()->find($token) : null;

        return $s ?? throw ApiException::make('sandbox.not_found', 'This test payment does not exist.', 404);
    }
}
