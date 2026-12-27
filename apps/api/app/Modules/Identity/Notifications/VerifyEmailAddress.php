<?php

declare(strict_types=1);

namespace App\Modules\Identity\Notifications;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\EmailVerificationLink;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class VerifyEmailAddress extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->onQueue('notifications');
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Verify your email address')
            ->greeting('Hello '.$notifiable->name.',')
            ->line('Confirm your email address to finish setting up your NELSIS CLOUD account.')
            ->action('Verify email address', EmailVerificationLink::url($notifiable))
            ->line('This link expires in 24 hours. If you did not create an account, you can ignore this email.');
    }
}
