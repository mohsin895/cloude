<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Channels;

use App\Core\Database\AuthModel;

/**
 * One way of reaching a person. send() returns a provider reference when the provider accepted the
 * message and throws SkipDelivery when this person or deployment cannot receive it (not an error); any
 * other exception is a failure and is retried.
 */
interface NotificationChannel
{
    public function name(): string;

    /** Why the channel cannot be used in this deployment, or null when it is configured. */
    public function unavailable(): ?string;

    /** @param array{topic:string,title:string,body:string,url:?string,context:array<string,string>} $message */
    public function send(AuthModel $to, array $message): ?string;
}
