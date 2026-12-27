<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class TopicMail extends Notification
{
    /** @param array{topic:string,title:string,body:string,url:?string,context:array<string,string>} $message */
    public function __construct(private readonly array $message) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject($this->message['title'])->greeting('Hello '.($notifiable->name ?? '').',');
        foreach (preg_split('/\R/', $this->message['body']) ?: [] as $line) {
            if (trim($line) !== '') {
                $mail->line($line);
            }
        }

        return $this->message['url'] ? $mail->action('Open', $this->message['url']) : $mail;
    }
}
