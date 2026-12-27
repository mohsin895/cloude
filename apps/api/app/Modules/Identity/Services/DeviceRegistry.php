<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use App\Core\Database\AuthModel;
use App\Modules\Identity\Models\UserDevice;
use Illuminate\Http\Request;

/**
 * Recognises the browser a sign-in comes from. The website sends a random device id (X-Device-Id, kept
 * in a long-lived httpOnly cookie); only HMAC-SHA256(device id, APP_KEY) is stored, so a database leak
 * does not reveal usable device ids.
 */
final class DeviceRegistry
{
    public static function hash(string $deviceId): string
    {
        return hash_hmac('sha256', 'device|'.$deviceId, (string) config('app.key'));
    }

    public static function deviceId(Request $request): ?string
    {
        $id = (string) $request->headers->get('X-Device-Id', '');

        return preg_match('/^[A-Za-z0-9_-]{32,128}$/', $id) ? $id : null;
    }

    /** Existing, non-revoked device for this principal, without recording anything. */
    public function find(AuthModel $owner, Request $request): ?UserDevice
    {
        $id = self::deviceId($request);
        if ($id === null) {
            return null;
        }

        return UserDevice::query()->where([
            'owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey(), 'device_hash' => self::hash($id),
        ])->whereNull('revoked_at')->first();
    }

    /**
     * Records a successful sign-in from the request's device.
     *
     * @return array{0: UserDevice|null, 1: bool} [device, isNew]
     */
    public function touch(AuthModel $owner, Request $request): array
    {
        $id = self::deviceId($request);
        if ($id === null) {
            return [null, true]; // no device id (API client): treated as new for notifications
        }
        $ua = UserAgent::parse($request->userAgent());
        $device = UserDevice::query()->firstOrNew([
            'owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey(), 'device_hash' => self::hash($id),
        ]);
        $isNew = ! $device->exists || $device->revoked_at !== null;
        $device->fill([
            'label' => $device->exists && ! $isNew ? $device->label : $ua['label'],
            'browser' => $ua['browser'], 'platform' => $ua['platform'],
            'first_seen_at' => $isNew ? now() : $device->first_seen_at, 'last_seen_at' => now(),
            'last_ip' => $request->ip(), 'revoked_at' => null,
            'trusted_until' => $isNew ? null : $device->trusted_until,
        ])->save();

        return [$device, $isNew];
    }
}
