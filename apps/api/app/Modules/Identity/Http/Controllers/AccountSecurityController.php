<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Core\Database\AuthModel;
use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Identity\Models\AccessToken;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Models\UserDevice;
use App\Modules\Identity\Services\SecurityNotifier;
use App\Modules\Identity\Services\SessionManager;
use App\Modules\Identity\Services\UserAgent;
use App\Modules\Security\Models\LoginAttempt;
use App\Modules\Security\Models\SecurityEvent;
use App\Modules\Security\Services\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Session management, device management, login history and security notifications for the signed-in
 * principal (customers under /auth, staff under /staff/auth — same behaviour).
 */
final class AccountSecurityController
{
    public function __construct(private readonly SessionManager $sessions, private readonly SecurityLog $security, private readonly TimePresenter $time, private readonly SecurityNotifier $notifier) {}

    public function sessions(Request $request): JsonResponse
    {
        return ApiResponse::ok($this->sessions->list($request->user(), $this->current($request))->values());
    }

    public function revokeSession(Request $request, int $session): JsonResponse
    {
        if ($this->current($request)?->id === $session) {
            throw ApiException::make('session.use_logout', 'Use sign out to end the current session.', 422);
        }
        if (! $this->sessions->revoke($request->user(), $session)) {
            throw ApiException::make('session.not_found', 'Session not found.', 404);
        }
        $this->security->event('session.revoked', $request->user(), $request, context: ['session_id' => $session]);

        return ApiResponse::noContent();
    }

    public function revokeOtherSessions(Request $request): JsonResponse
    {
        $count = $this->sessions->revokeAll($request->user(), $this->current($request)?->id);
        $this->security->event('session.revoked_others', $request->user(), $request, 'warning', ['count' => $count]);
        if ($count > 0) {
            $this->notifier->send($request->user(), 'sessions_revoked', ['count' => $count]);
        }

        return ApiResponse::ok(['revoked' => $count]);
    }

    public function devices(Request $request): JsonResponse
    {
        /** @var AuthModel $user */
        $user = $request->user();
        $currentDevice = $this->current($request)?->user_device_id;
        $active = AccessToken::query()->where(['tokenable_type' => $user->getMorphClass(), 'tokenable_id' => $user->getKey(), 'kind' => 'session'])
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->whereNotNull('user_device_id')->select('user_device_id', DB::raw('count(*) as n'))->groupBy('user_device_id')->pluck('n', 'user_device_id');

        return ApiResponse::ok(UserDevice::query()->where(['owner_type' => $user->getMorphClass(), 'owner_id' => $user->getKey()])
            ->whereNull('revoked_at')->orderByDesc('last_seen_at')->get()
            ->map(fn (UserDevice $d) => [
                'id' => $d->id, 'label' => $d->label, 'browser' => $d->browser, 'platform' => $d->platform,
                'last_ip' => $d->last_ip, 'current' => $d->id === $currentDevice, 'active_sessions' => (int) ($active[$d->id] ?? 0),
                'trusted' => $d->isTrusted(), 'trusted_until' => $d->isTrusted() ? $this->time->iso($d->trusted_until) : null,
                'first_seen_at' => $this->time->iso($d->first_seen_at), 'last_seen_at' => $this->time->iso($d->last_seen_at),
            ])->values());
    }

    public function updateDevice(Request $request, string $device): JsonResponse
    {
        $data = $request->validate(['label' => ['required', 'string', 'min:1', 'max:120']]);
        $d = $this->device($request, $device);
        $d->update(['label' => $data['label']]);

        return ApiResponse::ok(['id' => $d->id, 'label' => $d->label]);
    }

    /** Forgets a device: signs out its sessions and removes MFA trust. */
    public function revokeDevice(Request $request, string $device): JsonResponse
    {
        $d = $this->device($request, $device);
        if ($d->id === $this->current($request)?->user_device_id) {
            throw ApiException::make('device.is_current', 'You cannot remove the device you are using. Sign out instead.', 422);
        }
        $count = DB::transaction(function () use ($d) {
            $n = $d->tokens()->delete();
            $d->forceFill(['revoked_at' => now(), 'trusted_until' => null])->save();

            return $n;
        });
        $this->security->event('device.revoked', $request->user(), $request, 'warning', ['device_id' => $d->id, 'sessions' => $count]);

        return ApiResponse::ok(['revoked' => true, 'sessions_revoked' => $count]);
    }

    public function untrustDevice(Request $request, string $device): JsonResponse
    {
        $d = $this->device($request, $device);
        $d->forceFill(['trusted_until' => null])->save();
        $this->security->event('device.untrusted', $request->user(), $request, context: ['device_id' => $d->id]);

        return ApiResponse::ok(['trusted' => false]);
    }

    public function loginHistory(Request $request): JsonResponse
    {
        /** @var AuthModel $user */
        $user = $request->user();
        $guard = $user instanceof StaffUser ? 'staff' : 'customer';
        $page = LoginAttempt::query()->where(['guard' => $guard, 'email' => $user->getAttribute('email')])
            ->orderByDesc('attempted_at')->orderByDesc('id')->paginate(min(100, (int) $request->query('per_page', 25)));

        $items = collect($page->items())->map(function (LoginAttempt $a) {
            $ua = UserAgent::parse($a->user_agent);

            return [
                'id' => $a->id, 'succeeded' => $a->succeeded, 'reason' => $a->failure_reason, 'ip' => $a->ip,
                'device' => $ua['label'], 'at' => $this->time->iso($a->attempted_at),
            ];
        });

        return ApiResponse::ok($items, ['pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]]);
    }

    public function securityEvents(Request $request): JsonResponse
    {
        /** @var AuthModel $user */
        $user = $request->user();
        $events = SecurityEvent::query()->where(['actor_type' => $user->getMorphClass(), 'actor_id' => $user->getKey()])
            ->orderByDesc('created_at')->limit(100)->get()
            ->map(fn (SecurityEvent $e) => ['type' => $e->type, 'severity' => $e->severity, 'ip' => $e->ip, 'at' => $this->time->iso($e->created_at)]);

        return ApiResponse::ok($events->values());
    }

    public function notifications(Request $request): JsonResponse
    {
        $list = $request->user()->notifications()->limit(50)->get()->map(fn ($n) => [
            'id' => $n->id, 'type' => $n->data['type'] ?? null, 'title' => $n->data['title'] ?? null, 'context' => $n->data['context'] ?? [],
            'read' => $n->getAttribute('read_at') !== null, 'at' => $this->time->iso($n->getAttribute('created_at')),
        ]);

        return ApiResponse::ok($list->values(), ['unread' => $request->user()->unreadNotifications()->count()]);
    }

    public function markNotificationsRead(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return ApiResponse::noContent();
    }

    private function current(Request $request): ?AccessToken
    {
        $t = $request->user()?->currentAccessToken();

        return $t instanceof AccessToken ? $t : null;
    }

    private function device(Request $request, string $id): UserDevice
    {
        /** @var AuthModel $user */
        $user = $request->user();

        return UserDevice::query()->whereKey($id)->where(['owner_type' => $user->getMorphClass(), 'owner_id' => $user->getKey()])->whereNull('revoked_at')->first()
            ?? throw ApiException::make('device.not_found', 'Device not found.', 404);
    }
}
