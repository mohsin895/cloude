<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Services;

use App\Core\Database\AuthModel;
use App\Modules\Administration\Models\NotificationTemplate;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Jobs\DeliverNotification;
use App\Modules\Notifications\Models\NotificationDelivery;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The one entry point for telling someone something. It picks the channels the topic allows and the
 * person wants (mandatory ones always), writes a delivery row per channel (the audit trail, and the
 * de-duplication guard through dedupe_key), and queues the sending. Callers never talk to a provider.
 */
final class Notifier
{
    private const TEMPLATE_CHANNEL = ['email' => 'mail', 'in_app' => 'database', 'sms' => 'sms', 'push' => 'push', 'whatsapp' => 'whatsapp'];

    public function __construct(private readonly Preferences $prefs, private readonly ChannelRegistry $channels) {}

    /**
     * @param  array<string, scalar|null>  $context  values for {placeholders} in the copy
     * @param  list<string>|null  $only  restrict to these channels (used to add SMS/push to an existing email)
     * @return array<string, string> channel => queued | duplicate | skipped
     */
    public function send(AuthModel $to, string $topic, array $context = [], ?string $dedupe = null, ?string $organizationId = null, ?array $only = null): array
    {
        $def = Topics::get($topic) ?? throw new \InvalidArgumentException("Unknown notification topic {$topic}.");
        $isStaff = $to instanceof StaffUser;
        $ctx = $this->clean($context);
        $result = [];

        foreach ($def['channels'] as $channel) {
            if ($only !== null && ! in_array($channel, $only, true)) {
                continue;
            }
            if ($isStaff ? ! in_array($channel, ['email', 'in_app'], true) : ! $this->prefs->enabled($to, $topic, $channel)) {
                continue;
            }
            $message = $this->render($to, $topic, $def, $channel, $ctx);
            $key = $dedupe !== null ? mb_substr($dedupe, 0, 190) : null;
            $unavailable = $this->channels->get($channel)->unavailable();

            try {
                // A savepoint, so a duplicate does not abort a transaction the caller may be inside.
                $delivery = DB::transaction(fn () => NotificationDelivery::query()->create([
                    'notifiable_type' => $to->getMorphClass(), 'notifiable_id' => (string) $to->getKey(), 'organization_id' => $organizationId,
                    'topic' => $topic, 'channel' => $channel, 'dedupe_key' => $key, 'title' => mb_substr($message['title'], 0, 200),
                    'status' => $unavailable ? 'skipped' : 'queued', 'reason' => $unavailable,
                ]));
            } catch (UniqueConstraintViolationException) {
                $result[$channel] = 'duplicate';

                continue;
            }
            if ($unavailable) {
                $result[$channel] = 'skipped';

                continue;
            }
            DeliverNotification::dispatch($delivery->id, $message);
            $result[$channel] = 'queued';
        }

        return $result;
    }

    /**
     * Sends to the organisation members whose role the topic is addressed to.
     *
     * @param  list<string>|null  $only
     * @param  array<string, scalar|null>  $context
     */
    public function sendToOrganization(string $organizationId, string $topic, array $context, string $dedupe, ?array $only = null): int
    {
        $def = Topics::get($topic) ?? throw new \InvalidArgumentException("Unknown notification topic {$topic}.");
        $roles = is_array($def['audience']) ? $def['audience'] : ['owner'];
        $ids = DB::table('organization_members as m')->join('roles as r', 'r.id', '=', 'm.role_id')
            ->where('m.organization_id', $organizationId)->whereIn('r.slug', $roles)->pluck('m.user_id');
        $n = 0;
        foreach (User::query()->whereKey($ids)->where('status', 'active')->get() as $user) {
            $this->send($user, $topic, $context, $dedupe.':'.$user->id, $organizationId, $only);
            $n++;
        }

        return $n;
    }

    /**
     * @param  iterable<StaffUser>  $staff
     * @param  array<string, scalar|null>  $context
     */
    public function sendToStaff(iterable $staff, string $topic, array $context, ?string $dedupe = null): int
    {
        $n = 0;
        foreach ($staff as $member) {
            $this->send($member, $topic, $context, $dedupe !== null ? $dedupe.':'.$member->id : null);
            $n++;
        }

        return $n;
    }

    /** Never lets a notification problem break the business action that caused it. */
    public static function quietly(callable $fn): void
    {
        try {
            $fn(app(self::class));
        } catch (\Throwable $e) {
            Log::warning('notification not sent: '.$e->getMessage(), ['exception' => $e::class]);
        }
    }

    /**
     * @param  array{title:string, body:string, url:?string}  $def
     * @param  array<string, string>  $ctx
     * @return array{topic:string,title:string,body:string,url:?string,context:array<string,string>}
     */
    private function render(AuthModel $to, string $topic, array $def, string $channel, array $ctx): array
    {
        $title = $def['title'];
        $body = $def['body'];
        $override = NotificationTemplate::query()->where(['key' => $topic, 'channel' => self::TEMPLATE_CHANNEL[$channel], 'active' => true])
            ->whereIn('locale', array_unique([(string) ($to->getAttribute('locale') ?: 'en'), 'en']))
            ->orderByRaw("case when locale = 'en' then 1 else 0 end")->first();
        if ($override && ! in_array($channel, ['whatsapp'], true)) {
            $title = $override->subject ?: $title;
            $body = $override->body;
        }
        $pairs = [];
        foreach ($ctx as $k => $v) {
            $pairs['{'.$k.'}'] = $v;
        }
        $fill = static fn (string $s): string => preg_replace('/\{[a-z_]+\}/', '', strtr($s, $pairs)) ?? $s;
        $path = $def['url'] ? $fill($def['url']) : null;

        return [
            'topic' => $topic, 'title' => $fill($title), 'body' => $fill($body),
            'url' => $path ? rtrim((string) config('nelsis.portal_url'), '/').$path : null, 'context' => $ctx,
        ];
    }

    /**
     * @param  array<string, scalar|null>  $context
     * @return array<string, string>
     */
    private function clean(array $context): array
    {
        $out = [];
        foreach ($context as $k => $v) {
            $out[(string) $k] = mb_substr((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', (string) $v), 0, 4000);
        }

        return $out;
    }
}
