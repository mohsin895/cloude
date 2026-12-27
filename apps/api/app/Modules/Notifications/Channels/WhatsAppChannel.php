<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Channels;

use App\Core\Database\AuthModel;
use App\Modules\Administration\Models\NotificationTemplate;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Models\WhatsappOptIn;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * WhatsApp Business Platform (Cloud API). Business-initiated messages are template messages only, and a
 * template must be approved by Meta first. We therefore send only when (1) the customer confirmed their
 * number in a double opt-in, (2) staff recorded an approved template for the topic (approval_status =
 * approved), and (3) the deployment has credentials. Anything else is skipped with the reason.
 *
 * The template's `body` lists the context keys, in order, that fill {{1}}, {{2}} ... of the approved text.
 */
final class WhatsAppChannel implements NotificationChannel
{
    public function name(): string
    {
        return 'whatsapp';
    }

    public function unavailable(): ?string
    {
        return match ((string) config('nelsis.notifications.whatsapp.driver', 'none')) {
            'cloud' => filled(config('nelsis.notifications.whatsapp.phone_number_id')) && filled(config('nelsis.notifications.whatsapp.access_token')) ? null : 'whatsapp_not_configured',
            'log' => app()->environment(['local', 'testing']) ? null : 'whatsapp_log_driver_not_allowed_here',
            default => 'whatsapp_not_configured',
        };
    }

    public function send(AuthModel $to, array $message): string
    {
        if (! $to instanceof User) {
            throw new SkipDelivery('whatsapp_customers_only');
        }
        if ($reason = $this->unavailable()) {
            throw new SkipDelivery($reason);
        }
        $optIn = WhatsappOptIn::query()->where(['user_id' => $to->id, 'status' => 'confirmed'])->first() ?? throw new SkipDelivery('no_whatsapp_opt_in');
        $template = NotificationTemplate::query()->where(['key' => $message['topic'], 'channel' => 'whatsapp', 'active' => true, 'approval_status' => 'approved'])
            ->whereNotNull('provider_template')->first() ?? throw new SkipDelivery('no_approved_whatsapp_template');

        $keys = array_values(array_filter(array_map('trim', explode(',', $template->body))));
        $params = array_map(fn (string $k) => ['type' => 'text', 'text' => mb_substr((string) ($message['context'][$k] ?? '-'), 0, 200)], $keys);

        if (config('nelsis.notifications.whatsapp.driver') === 'log') {
            Log::info('whatsapp (log driver, not sent)', ['to_last4' => substr($optIn->phone, -4), 'template' => $template->provider_template]);

            return 'log:'.bin2hex(random_bytes(4));
        }

        $cfg = config('nelsis.notifications.whatsapp');
        $res = Http::withToken((string) $cfg['access_token'])->timeout(15)
            ->post("https://graph.facebook.com/{$cfg['api_version']}/{$cfg['phone_number_id']}/messages", [
                'messaging_product' => 'whatsapp', 'to' => ltrim($optIn->phone, '+'), 'type' => 'template',
                'template' => ['name' => $template->provider_template, 'language' => ['code' => $template->locale], 'components' => $params === [] ? [] : [['type' => 'body', 'parameters' => $params]]],
            ]);
        if (! $res->successful()) {
            if ($res->clientError()) {
                throw new SkipDelivery('whatsapp_rejected_'.($res->json('error.code') ?? $res->status()));
            }
            throw new \RuntimeException('WhatsApp Cloud API answered HTTP '.$res->status());
        }

        return (string) $res->json('messages.0.id');
    }
}
