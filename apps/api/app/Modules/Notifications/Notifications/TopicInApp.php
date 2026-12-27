<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Notifications;

use Illuminate\Notifications\Notification;

/** Stored in the same shape as account security notices so one list shows both. */
final class TopicInApp extends Notification
{
    /** @param array{topic:string,title:string,body:string,url:?string,context:array<string,string>} $message */
    public function __construct(private readonly array $message) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return ['type' => $this->message['topic'], 'title' => $this->message['title'], 'body' => $this->message['body'], 'url' => $this->message['url'], 'context' => $this->message['context']];
    }
}
