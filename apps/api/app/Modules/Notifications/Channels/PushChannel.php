<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Channels;

use App\Core\Database\AuthModel;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Models\PushDevice;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Push through Firebase Cloud Messaging (HTTP v1) to the devices a customer registered. Web, Android and
 * iOS apps all register an FCM token. Needs a service account (project id, client email, private key); the
 * credentials stay on the server. A token FCM reports as unregistered is revoked.
 */
final class PushChannel implements NotificationChannel
{
    public function name(): string
    {
        return 'push';
    }

    public function unavailable(): ?string
    {
        return match ((string) config('nelsis.notifications.push.driver', 'none')) {
            'fcm' => filled(config('nelsis.notifications.push.fcm.project_id')) && filled(config('nelsis.notifications.push.fcm.client_email')) && filled(config('nelsis.notifications.push.fcm.private_key')) ? null : 'push_not_configured',
            'log' => app()->environment(['local', 'testing']) ? null : 'push_log_driver_not_allowed_here',
            default => 'push_not_configured',
        };
    }

    public function send(AuthModel $to, array $message): string
    {
        if (! $to instanceof User) {
            throw new SkipDelivery('push_customers_only');
        }
        if ($reason = $this->unavailable()) {
            throw new SkipDelivery($reason);
        }
        $devices = PushDevice::query()->where('user_id', $to->id)->whereNull('revoked_at')->get();
        if ($devices->isEmpty()) {
            throw new SkipDelivery('no_registered_device');
        }
        if (config('nelsis.notifications.push.driver') === 'log') {
            Log::info('push (log driver, not sent)', ['devices' => $devices->count(), 'title' => $message['title']]);

            return 'log:'.bin2hex(random_bytes(4));
        }

        $token = $this->accessToken();
        $project = (string) config('nelsis.notifications.push.fcm.project_id');
        $accepted = [];
        $lastError = null;
        foreach ($devices as $device) {
            $res = Http::withToken($token)->timeout(15)->post("https://fcm.googleapis.com/v1/projects/{$project}/messages:send", ['message' => [
                'token' => $device->token,
                'notification' => ['title' => mb_substr($message['title'], 0, 120), 'body' => mb_substr($message['body'], 0, 240)],
                'data' => array_filter(['topic' => $message['topic'], 'url' => $message['url']]),
            ]]);
            if ($res->successful()) {
                $accepted[] = (string) $res->json('name');
            } elseif ($res->status() === 404 || $res->json('error.details.0.errorCode') === 'UNREGISTERED') {
                $device->forceFill(['revoked_at' => now()])->save();
            } else {
                $lastError = 'FCM answered HTTP '.$res->status();
            }
        }
        if ($accepted === []) {
            throw $lastError ? new \RuntimeException($lastError) : new SkipDelivery('no_registered_device');
        }

        return $accepted[0];
    }

    private function accessToken(): string
    {
        return Cache::remember('fcm:access_token', 3000, function (): string {
            $cfg = config('nelsis.notifications.push.fcm');
            $now = time();
            $b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
            $unsigned = $b64((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.$b64((string) json_encode([
                'iss' => $cfg['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600,
            ]));
            $key = openssl_pkey_get_private(str_replace('\n', "\n", (string) $cfg['private_key'])) ?: throw new \RuntimeException('The FCM private key is not readable.');
            openssl_sign($unsigned, $sig, $key, OPENSSL_ALGO_SHA256);
            $res = Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/token', ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $unsigned.'.'.$b64($sig)]);
            if (! $res->successful() || blank($res->json('access_token'))) {
                throw new \RuntimeException('Google did not issue an FCM access token (HTTP '.$res->status().').');
            }

            return (string) $res->json('access_token');
        });
    }
}
