<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Services;

use App\Modules\Notifications\Channels\EmailChannel;
use App\Modules\Notifications\Channels\InAppChannel;
use App\Modules\Notifications\Channels\NotificationChannel;
use App\Modules\Notifications\Channels\PushChannel;
use App\Modules\Notifications\Channels\SmsChannel;
use App\Modules\Notifications\Channels\WhatsAppChannel;

final class ChannelRegistry
{
    /** @return array<string, class-string<NotificationChannel>> */
    private function classes(): array
    {
        return ['email' => EmailChannel::class, 'in_app' => InAppChannel::class, 'sms' => SmsChannel::class, 'push' => PushChannel::class, 'whatsapp' => WhatsAppChannel::class]
            + (array) config('nelsis.notifications.extra_channels', []);
    }

    public function get(string $name): NotificationChannel
    {
        return app($this->classes()[$name] ?? throw new \InvalidArgumentException("Unknown notification channel {$name}."));
    }

    /** @return array<string, string|null> channel => reason it is unavailable (null = ready) */
    public function status(): array
    {
        $out = [];
        foreach (array_keys($this->classes()) as $name) {
            $out[$name] = $this->get($name)->unavailable();
        }

        return $out;
    }
}
