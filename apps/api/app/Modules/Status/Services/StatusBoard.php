<?php

declare(strict_types=1);

namespace App\Modules\Status\Services;

use App\Modules\Status\Models\StatusIncident;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What the public status page shows. Everything here is derived from incidents that staff declared and published:
 * nothing is measured automatically, so a component with no open incident is shown as "operational" only in the sense
 * that none has been reported, and the page says so.
 */
final class StatusBoard
{
    private const SEVERITY = ['operational' => 0, 'maintenance' => 1, 'degraded' => 2, 'partial_outage' => 3, 'major_outage' => 4];

    private const OPEN_INCIDENT = ['investigating', 'identified', 'monitoring'];

    private const OPEN_MAINTENANCE = ['scheduled', 'in_progress'];

    /** @return array<string, mixed> */
    public function summary(): array
    {
        $open = DB::table('status_incidents')->where('published', true)
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('kind', 'incident')->whereIn('status', self::OPEN_INCIDENT))->orWhere(fn ($w) => $w->where('kind', 'maintenance')->whereIn('status', self::OPEN_MAINTENANCE)))
            ->orderByDesc('started_at')->get();
        $links = DB::table('status_incident_components')->whereIn('incident_id', $open->pluck('id'))->get()->groupBy('component_id');
        $byIncident = $open->keyBy('id');

        $components = DB::table('status_components')->where('visible', true)->orderBy('sort')->orderBy('name')->get()->map(function ($c) use ($links, $byIncident) {
            $state = 'operational';
            foreach ($links[$c->id] ?? [] as $l) {
                $inc = $byIncident[$l->incident_id] ?? null;
                // A scheduled window that has not started yet does not affect the component.
                if (! $inc || ($inc->kind === 'maintenance' && $inc->status === 'scheduled')) {
                    continue;
                }
                $s = $inc->kind === 'maintenance' ? 'maintenance' : ($l->impact === 'none' ? 'operational' : $l->impact);
                if (self::SEVERITY[$s] > self::SEVERITY[$state]) {
                    $state = $s;
                }
            }

            return ['id' => $c->id, 'slug' => $c->slug, 'name' => $c->name, 'group' => $c->group_name, 'description' => $c->description, 'state' => $state];
        })->values();

        $worst = $components->max(fn ($c) => self::SEVERITY[$c['state']]) ?? 0;
        $overall = array_search($worst, self::SEVERITY, true);

        return [
            'overall' => $overall ?: 'operational',
            'components' => $components,
            'incidents' => $open->where('kind', 'incident')->map(fn ($i) => $this->incident($i))->values(),
            'maintenance' => $open->where('kind', 'maintenance')->map(fn ($i) => $this->incident($i))->values(),
            'notice' => 'Status is reported by the Nelsis team. A component shown as operational has no open incident; it is not an automated health check.',
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function history(int $days = 90): array
    {
        $rows = DB::table('status_incidents')->where('published', true)->where('started_at', '>=', now()->subDays($days))->orderByDesc('started_at')->limit(200)->get();

        return ['days' => $days, 'incidents' => $rows->map(fn ($i) => $this->incident($i))->values()];
    }

    /** @return array<string, mixed> */
    public function incident(object $i): array
    {
        $iso = fn (?string $v) => $v ? CarbonImmutable::parse($v)->toIso8601String() : null;

        return [
            'id' => $i->id, 'title' => $i->title, 'kind' => $i->kind, 'status' => $i->status, 'impact' => $i->impact,
            'started_at' => $iso($i->started_at), 'scheduled_end_at' => $iso($i->scheduled_end_at), 'resolved_at' => $iso($i->resolved_at),
            'components' => DB::table('status_incident_components as l')->join('status_components as c', 'c.id', '=', 'l.component_id')->where('l.incident_id', $i->id)->get(['c.slug', 'c.name', 'l.impact'])->map(fn ($c) => (array) $c)->values(),
            'updates' => DB::table('status_incident_updates')->where('incident_id', $i->id)->orderByDesc('created_at')->get(['status', 'body', 'created_at'])->map(fn ($u) => ['status' => $u->status, 'body' => $u->body, 'at' => $iso($u->created_at)])->values(),
        ];
    }

    /** Stateless unsubscribe token: the subscriber id signed with the app key, so every e-mail can carry a working link. */
    public static function unsubscribeToken(string $subscriberId): string
    {
        return $subscriberId.'.'.hash_hmac('sha256', 'status-unsubscribe:'.$subscriberId, (string) config('app.key'));
    }

    public static function subscriberFromToken(string $token): ?string
    {
        [$id, $sig] = array_pad(explode('.', $token, 2), 2, '');

        return preg_match('/^[0-9a-z]{26}$/', $id) && hash_equals(hash_hmac('sha256', 'status-unsubscribe:'.$id, (string) config('app.key')), $sig) ? $id : null;
    }

    public function find(string $id): ?StatusIncident
    {
        return preg_match('/^[0-9a-z]{26}$/', $id) ? StatusIncident::query()->find($id) : null;
    }
}
