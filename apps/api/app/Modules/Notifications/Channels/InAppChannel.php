<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Channels;

use App\Core\Database\AuthModel;
use App\Modules\Notifications\Notifications\TopicInApp;

final class InAppChannel implements NotificationChannel
{
    public function name(): string
    {
        return 'in_app';
    }

    public function unavailable(): ?string
    {
        return null;
    }

    public function send(AuthModel $to, array $message): ?string
    {
        // Written synchronously: the notification list is the source of truth for "what happened".
        $to->notifyNow(new TopicInApp($message), ['database']);

        return null;
    }
}
