<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers\Admin;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\SessionManager;
use App\Modules\Security\Models\IpBlock;
use App\Modules\Security\Models\SecurityEvent;
use App\Modules\Security\Services\IpRules;
use App\Modules\Security\Services\SecurityLog;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

/** IP blocks, security events and customer session administration for staff. */
final class SecurityAdminController
{
    public function __construct(private readonly IpRules $ips, private readonly SecurityLog $security, private readonly SessionManager $sessions, private readonly TimePresenter $time) {}

    public function ipBlocks(): JsonResponse
    {
        return ApiResponse::ok(IpBlock::query()->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderByDesc('created_at')->get()->map(fn (IpBlock $b) => [
                'id' => $b->id, 'cidr' => $b->cidr, 'reason' => $b->reason, 'automatic' => $b->automatic,
                'expires_at' => $b->expires_at ? $this->time->iso($b->expires_at) : null, 'created_at' => $this->time->iso($b->created_at),
            ]));
    }

    public function blockIp(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cidr' => ['required', 'string', 'max:43'],
            'reason' => ['required', 'string', 'max:300'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);
        [$ip, $bits] = array_pad(explode('/', $data['cidr'], 2), 2, null);
        if (! filter_var($ip, FILTER_VALIDATE_IP) || ($bits !== null && (! ctype_digit($bits) || (int) $bits > (str_contains($ip, ':') ? 128 : 32)))) {
            throw ApiException::make('validation.failed', 'Enter an IP address or CIDR range.', 422, ['errors' => ['cidr' => ['Enter an IP address or CIDR range.']]]);
        }
        if (IpUtils::checkIp((string) $request->ip(), [$data['cidr']])) {
            throw ApiException::make('security.block_self', 'This range includes your own address.', 422);
        }
        $block = $this->ips->block($data['cidr'], $data['reason'], isset($data['expires_at']) ? CarbonImmutable::parse($data['expires_at']) : null, false, $request->user()->id);
        $this->security->event('security.ip_blocked', $request->user(), $request, 'warning', ['cidr' => $data['cidr']]);

        return ApiResponse::created(['id' => $block->id, 'cidr' => $block->cidr]);
    }

    public function unblockIp(Request $request, string $block): JsonResponse
    {
        $model = IpBlock::query()->findOrFail($block);
        $this->ips->unblock($model);
        $this->security->event('security.ip_unblocked', $request->user(), $request, 'warning', ['cidr' => $model->cidr]);

        return ApiResponse::noContent();
    }

    public function events(Request $request): JsonResponse
    {
        $page = SecurityEvent::query()
            ->when($request->query('severity'), fn ($q, $s) => $q->where('severity', $s))
            ->when($request->query('type'), fn ($q, $t) => $q->where('type', $t))
            ->orderByDesc('created_at')->paginate(50);

        return ApiResponse::ok($page->through(fn (SecurityEvent $e) => [
            'id' => $e->id, 'type' => $e->type, 'severity' => $e->severity, 'actor_type' => $e->actor_type, 'actor_id' => $e->actor_id,
            'ip' => $e->ip, 'context' => $e->context, 'at' => $this->time->iso($e->created_at),
        ]));
    }

    public function customerSessions(User $user): JsonResponse
    {
        return ApiResponse::ok([
            'locked_until' => $user->locked_until?->isFuture() ? $this->time->iso($user->locked_until) : null,
            'sessions' => $this->sessions->list($user, null)->values(),
        ]);
    }

    public function revokeCustomerSessions(Request $request, User $user): JsonResponse
    {
        $n = $this->sessions->revokeAll($user, includeApi: (bool) $request->boolean('include_api_tokens'));
        $this->security->event('customer.sessions_revoked_by_staff', $user, $request, 'warning', ['by' => $request->user()->id, 'count' => $n]);

        return ApiResponse::ok(['revoked' => $n]);
    }

    public function unlockCustomer(Request $request, User $user): JsonResponse
    {
        $user->forceFill(['locked_until' => null, 'failures_reset_at' => now()])->save();
        $this->security->event('account.unlocked_by_staff', $user, $request, 'warning', ['by' => $request->user()->id]);

        return ApiResponse::ok(['locked' => false]);
    }
}
