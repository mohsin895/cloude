<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Channels\SmsChannel;
use App\Modules\Notifications\Models\PushDevice;
use App\Modules\Notifications\Models\WhatsappOptIn;
use App\Modules\Notifications\Services\ChannelRegistry;
use App\Modules\Notifications\Services\Preferences;
use App\Modules\Notifications\Services\Topics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** A customer's own channel choices, push devices and WhatsApp consent. */
final class PreferencesController
{
    public function __construct(private readonly Preferences $prefs, private readonly ChannelRegistry $channels, private readonly SmsChannel $sms) {}

    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $status = $this->channels->status();
        $wa = WhatsappOptIn::query()->where('user_id', $user->id)->first();

        return ApiResponse::ok([
            'groups' => collect(Topics::GROUPS)->except('staff_support')->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'matrix' => $this->prefs->matrix($user),
            // A channel the deployment has not configured is shown as unavailable instead of pretending to work.
            'channels' => collect(Topics::CHANNELS)->map(fn ($c) => ['key' => $c, 'available' => $status[$c] === null, 'reason' => $status[$c]])->values(),
            'sms' => ['verified_phone' => $this->sms->verifiedPhone($user) !== null],
            'push' => ['devices' => PushDevice::query()->where('user_id', $user->id)->whereNull('revoked_at')->get()->map(fn ($d) => ['id' => $d->id, 'platform' => $d->platform, 'label' => $d->label, 'last_seen_at' => $d->last_seen_at?->toIso8601String()])->values()],
            'whatsapp' => ['status' => $wa->status ?? 'none', 'phone_last4' => $wa && $wa->status === 'confirmed' ? substr($wa->phone, -4) : null],
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'preferences' => ['required', 'array', 'min:1', 'max:40'],
            'preferences.*.group' => ['required', Rule::in(array_keys(Topics::GROUPS)), Rule::notIn(['staff_support'])],
            'preferences.*.channel' => ['required', Rule::in(Topics::CHANNELS)],
            'preferences.*.enabled' => ['required', 'boolean'],
        ]);
        $matrix = $this->prefs->matrix($request->user());
        foreach ($data['preferences'] as $p) {
            $cell = $matrix[$p['group']][$p['channel']] ?? null;
            if ($cell === null) {
                throw ApiException::make('notifications.unknown_channel', 'That channel is not used for this kind of message.', 422);
            }
            if ($cell['locked'] && ! $p['enabled']) {
                throw ApiException::make('notifications.locked', 'Important account and billing messages cannot be switched off on this channel.', 422);
            }
            $this->prefs->set($request->user(), $p['group'], $p['channel'], (bool) $p['enabled']);
        }

        return $this->show($request);
    }

    public function registerDevice(Request $request): JsonResponse
    {
        $d = $request->validate(['token' => ['required', 'string', 'min:20', 'max:4096'], 'platform' => ['required', Rule::in(['web', 'android', 'ios'])], 'label' => ['sometimes', 'nullable', 'string', 'max:120']]);
        $hash = hash('sha256', $d['token']);
        $device = PushDevice::query()->firstOrNew(['token_hash' => $hash]);
        $device->forceFill(['user_id' => $request->user()->id, 'token' => $d['token'], 'platform' => $d['platform'], 'label' => $d['label'] ?? null, 'last_seen_at' => now(), 'revoked_at' => null])->save();

        return ApiResponse::created(['id' => $device->id]);
    }

    public function removeDevice(Request $request, string $device): JsonResponse
    {
        $row = PushDevice::query()->whereKey($device)->where('user_id', $request->user()->id)->first() ?? throw ApiException::make('push.not_found', 'Device not found.', 404);
        $row->forceFill(['revoked_at' => now()])->save();

        return ApiResponse::noContent();
    }

    /**
     * WhatsApp opt-in. We only message the number the customer already verified by code, after they
     * explicitly agree; there is no way to enrol a number typed in here.
     */
    public function whatsappOptIn(Request $request): JsonResponse
    {
        $request->validate(['consent' => ['required', 'accepted']]);
        /** @var User $user */
        $user = $request->user();
        $phone = $this->sms->verifiedPhone($user) ?? throw ApiException::make('whatsapp.phone_unverified', 'Verify your phone number in your profile first. We only use WhatsApp on a verified number.', 422);
        WhatsappOptIn::query()->updateOrCreate(['user_id' => $user->id], ['phone' => $phone, 'status' => 'confirmed', 'confirmed_at' => now(), 'revoked_at' => null]);

        return $this->show($request);
    }

    public function whatsappOptOut(Request $request): JsonResponse
    {
        WhatsappOptIn::query()->where('user_id', $request->user()->id)->update(['status' => 'revoked', 'revoked_at' => now()]);

        return $this->show($request);
    }
}
