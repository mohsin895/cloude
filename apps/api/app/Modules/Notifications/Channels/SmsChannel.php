<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Channels;

use App\Core\Database\AuthModel;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * SMS to a phone number the customer has verified. Drivers: "twilio" (real) and "log" (local and testing
 * only: nothing leaves the machine). With no driver the channel reports itself unavailable and every SMS is
 * recorded as skipped, never as sent.
 */
final class SmsChannel implements NotificationChannel
{
    public function name(): string
    {
        return 'sms';
    }

    public function unavailable(): ?string
    {
        return match ($this->driver()) {
            'twilio' => filled(config('nelsis.notifications.sms.twilio.sid')) && filled(config('nelsis.notifications.sms.twilio.token'))
                && (filled(config('nelsis.notifications.sms.twilio.from')) || filled(config('nelsis.notifications.sms.twilio.messaging_service_sid'))) ? null : 'sms_not_configured',
            'log' => app()->environment(['local', 'testing']) ? null : 'sms_log_driver_not_allowed_here',
            default => 'sms_not_configured',
        };
    }

    public function send(AuthModel $to, array $message): string
    {
        if (! $to instanceof User) {
            throw new SkipDelivery('sms_customers_only');
        }
        if ($reason = $this->unavailable()) {
            throw new SkipDelivery($reason);
        }
        $phone = $this->verifiedPhone($to) ?? throw new SkipDelivery('no_verified_phone');
        $text = mb_substr($message['title'].($message['url'] ? ' '.$message['url'] : ''), 0, 300);

        if ($this->driver() === 'log') {
            Log::info('sms (log driver, not sent)', ['to_last4' => substr($phone, -4), 'text' => $text]);

            return 'log:'.bin2hex(random_bytes(4));
        }

        $cfg = config('nelsis.notifications.sms.twilio');
        $payload = ['To' => $phone, 'Body' => $text] + (filled($cfg['messaging_service_sid'] ?? null) ? ['MessagingServiceSid' => $cfg['messaging_service_sid']] : ['From' => $cfg['from']]);
        $res = Http::asForm()->withBasicAuth((string) $cfg['sid'], (string) $cfg['token'])->timeout(15)
            ->post('https://api.twilio.com/2010-04-01/Accounts/'.$cfg['sid'].'/Messages.json', $payload);
        if (! $res->successful()) {
            // A 4xx is the provider refusing this message (bad number, opted out); retrying cannot help.
            if ($res->clientError()) {
                throw new SkipDelivery('sms_rejected_'.($res->json('code') ?? $res->status()));
            }
            throw new \RuntimeException('Twilio answered HTTP '.$res->status());
        }

        return (string) $res->json('sid');
    }

    public function verifiedPhone(User $user): ?string
    {
        $phone = preg_replace('/[\s()-]/', '', (string) $user->phone);
        $verified = DB::table('customer_profiles')->where('user_id', $user->id)->whereNotNull('phone_verified_at')->exists();

        return $verified && preg_match('/^\+[1-9]\d{7,14}$/', (string) $phone) ? $phone : null;
    }

    private function driver(): string
    {
        return (string) config('nelsis.notifications.sms.driver', 'none');
    }
}
