<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Http\Controllers\Admin;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Administration\Models\NotificationTemplate;
use App\Modules\Notifications\Models\NotificationDelivery;
use App\Modules\Notifications\Services\ChannelRegistry;
use App\Modules\Notifications\Services\Topics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** What is configured, what was sent and what failed, and the copy staff may adjust. */
final class NotificationAdminController
{
    private const TEMPLATE_CHANNEL = ['email' => 'mail', 'in_app' => 'database', 'sms' => 'sms', 'push' => 'push', 'whatsapp' => 'whatsapp'];

    public function __construct(private readonly ChannelRegistry $channels, private readonly AuditLogger $audit) {}

    public function channels(): JsonResponse
    {
        $status = $this->channels->status();

        return ApiResponse::ok(collect($status)->map(fn ($reason, $name) => [
            'channel' => $name, 'ready' => $reason === null, 'reason' => $reason,
            'driver' => in_array($name, ['sms', 'push', 'whatsapp'], true) ? (string) config("nelsis.notifications.{$name}.driver") : 'built-in',
        ])->values());
    }

    public function deliveries(Request $request): JsonResponse
    {
        $f = $request->validate([
            'status' => ['sometimes', 'nullable', Rule::in(['queued', 'sent', 'failed', 'skipped'])], 'channel' => ['sometimes', 'nullable', Rule::in(Topics::CHANNELS)],
            'topic' => ['sometimes', 'nullable', 'string', 'max:80'],
        ]);
        $q = NotificationDelivery::query()->orderByDesc('created_at')
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))->when($f['channel'] ?? null, fn ($q, $v) => $q->where('channel', $v))
            ->when($f['topic'] ?? null, fn ($q, $v) => $q->where('topic', 'like', str_replace(['%', '_'], ['\%', '\_'], $v).'%'));

        return ApiResponse::ok($q->paginate(30)->through(fn (NotificationDelivery $d) => [
            'id' => $d->id, 'topic' => $d->topic, 'channel' => $d->channel, 'status' => $d->status, 'reason' => $d->reason, 'title' => $d->title,
            'recipient_type' => $d->notifiable_type, 'provider' => $d->provider, 'error' => $d->error, 'attempts' => $d->attempts,
            'sent_at' => $d->sent_at?->toIso8601String(), 'created_at' => $d->created_at?->toIso8601String(),
        ]), ['summary' => NotificationDelivery::query()->where('created_at', '>=', now()->subDay())->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')]);
    }

    public function templates(): JsonResponse
    {
        $overrides = NotificationTemplate::query()->where('locale', 'en')->get()->groupBy('key');

        return ApiResponse::ok(collect(Topics::ALL)->map(fn ($def, $topic) => [
            'topic' => $topic, 'group' => $def['group'], 'default_title' => $def['title'], 'default_body' => $def['body'], 'channels' => $def['channels'],
            'overrides' => ($overrides[$topic] ?? collect())->map(fn ($t) => ['channel' => $t->channel, 'subject' => $t->subject, 'body' => $t->body, 'active' => $t->active, 'provider_template' => $t->provider_template, 'approval_status' => $t->approval_status])->values(),
        ])->values());
    }

    public function saveTemplate(Request $request, string $topic, string $channel): JsonResponse
    {
        abort_unless(isset(Topics::ALL[$topic]) && isset(self::TEMPLATE_CHANNEL[$channel]) && in_array($channel, Topics::ALL[$topic]['channels'], true), 404);
        $d = $request->validate([
            'subject' => ['nullable', 'string', 'max:200'], 'body' => ['required', 'string', 'max:5000'], 'active' => ['sometimes', 'boolean'],
            'provider_template' => ['sometimes', 'nullable', 'string', 'max:120'], 'approval_status' => ['sometimes', Rule::in(['none', 'pending', 'approved', 'rejected'])],
        ]);
        if ($channel !== 'whatsapp') {
            unset($d['provider_template'], $d['approval_status']);
        } elseif (($d['approval_status'] ?? null) === 'approved' && blank($d['provider_template'] ?? null)) {
            throw ApiException::make('notifications.template_name_required', 'An approved WhatsApp template needs the template name registered with Meta.', 422);
        }
        $t = NotificationTemplate::query()->updateOrCreate(['key' => $topic, 'channel' => self::TEMPLATE_CHANNEL[$channel], 'locale' => 'en'], $d + ['active' => true]);
        $this->audit->record('notification.template_saved', $t, context: ['topic' => $topic, 'channel' => $channel]);

        return ApiResponse::ok(['saved' => true]);
    }
}
