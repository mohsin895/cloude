<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Jobs;

use App\Core\Database\AuthModel;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Channels\SkipDelivery;
use App\Modules\Notifications\Models\NotificationDelivery;
use App\Modules\Notifications\Services\ChannelRegistry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Sends one notification on one channel and records the outcome on its delivery row. */
final class DeliverNotification implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 4;

    /** @param array{topic:string,title:string,body:string,url:?string,context:array<string,string>} $message */
    public function __construct(public readonly string $deliveryId, public readonly array $message)
    {
        $this->onQueue('notifications');
        $this->afterCommit();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(ChannelRegistry $channels): void
    {
        $d = NotificationDelivery::query()->find($this->deliveryId);
        if (! $d || $d->status === 'sent' || $d->status === 'skipped') {
            return;
        }
        $to = $this->recipient($d);
        $d->forceFill(['attempts' => $d->attempts + 1])->save();
        if (! $to) {
            $d->forceFill(['status' => 'skipped', 'reason' => 'recipient_not_found'])->save();

            return;
        }
        try {
            $ref = $channels->get($d->channel)->send($to, $this->message);
            $d->forceFill(['status' => 'sent', 'sent_at' => now(), 'provider_ref' => $ref, 'error' => null, 'provider' => $d->channel === 'email' || $d->channel === 'in_app' ? null : (string) config('nelsis.notifications.'.$d->channel.'.driver')])->save();
        } catch (SkipDelivery $e) {
            $d->forceFill(['status' => 'skipped', 'reason' => mb_substr($e->getMessage(), 0, 200)])->save();
        } catch (\Throwable $e) {
            $d->forceFill(['status' => $this->attempts() >= $this->tries ? 'failed' : 'queued', 'error' => mb_substr($e->getMessage(), 0, 1000)])->save();
            throw $e;
        }
    }

    public function failed(\Throwable $e): void
    {
        NotificationDelivery::query()->whereKey($this->deliveryId)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000)]);
    }

    private function recipient(NotificationDelivery $d): ?AuthModel
    {
        return match ($d->notifiable_type) {
            'users' => User::query()->find($d->notifiable_id),
            'staff_users' => StaffUser::query()->find($d->notifiable_id),
            default => null,
        };
    }
}
