<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Channels;

use App\Core\Database\AuthModel;
use App\Modules\Notifications\Notifications\TopicMail;

final class EmailChannel implements NotificationChannel
{
    public function name(): string
    {
        return 'email';
    }

    public function unavailable(): ?string
    {
        return null;
    }

    public function send(AuthModel $to, array $message): ?string
    {
        if (blank($to->getAttribute('email'))) {
            throw new SkipDelivery('no_email_address');
        }
        $to->notifyNow(new TopicMail($message), ['mail']);

        return null;
    }
}
