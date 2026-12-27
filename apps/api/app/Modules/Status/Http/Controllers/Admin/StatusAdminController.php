<?php

declare(strict_types=1);

namespace App\Modules\Status\Http\Controllers\Admin;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Status\Models\StatusComponent;
use App\Modules\Status\Models\StatusIncident;
use App\Modules\Status\Services\StatusBoard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Staff declare, update and resolve incidents and maintenance. Publishing is a separate, deliberate step. */
final class StatusAdminController
{
    public function __construct(private readonly StatusBoard $board, private readonly AuditLogger $audit) {}

    public function index(): JsonResponse
    {
        return ApiResponse::ok([
            'components' => StatusComponent::query()->orderBy('sort')->orderBy('name')->get(['id', 'slug', 'name', 'group_name', 'description', 'sort', 'visible']),
            'incidents' => DB::table('status_incidents')->orderByDesc('started_at')->limit(100)->get()->map(fn ($i) => $this->board->incident($i) + ['published' => (bool) $i->published, 'subscribers_notified_at' => $i->subscribers_notified_at])->values(),
            'subscribers' => ['confirmed' => DB::table('status_subscribers')->whereNotNull('confirmed_at')->whereNull('unsubscribed_at')->count()],
        ]);
    }

    public function saveComponent(Request $request, ?string $component = null): JsonResponse
    {
        $d = $request->validate(['slug' => ['required', 'string', 'regex:/^[a-z0-9-]{2,60}$/', Rule::unique('status_components', 'slug')->ignore($component)], 'name' => ['required', 'string', 'max:120'],
            'group_name' => ['sometimes', 'nullable', 'string', 'max:80'], 'description' => ['sometimes', 'nullable', 'string', 'max:300'], 'sort' => ['sometimes', 'integer', 'between:0,1000'], 'visible' => ['sometimes', 'boolean']]);
        $m = $component ? StatusComponent::query()->findOrFail($component) : new StatusComponent;
        $m->fill($d)->save();
        $this->audit->record('status.component.saved', $m, null, $m->only(['slug', 'name', 'visible']), []);

        return $this->index();
    }

    public function create(Request $request): JsonResponse
    {
        $d = $request->validate([
            'title' => ['required', 'string', 'min:4', 'max:200'], 'kind' => ['required', Rule::in(['incident', 'maintenance'])], 'impact' => ['required', Rule::in(['none', 'minor', 'major', 'critical'])],
            'message' => ['required', 'string', 'min:5', 'max:5000'], 'started_at' => ['sometimes', 'nullable', 'date'], 'scheduled_end_at' => ['sometimes', 'nullable', 'date', 'after:started_at'],
            'components' => ['required', 'array', 'min:1', 'max:30'], 'components.*.id' => ['required', 'string', Rule::exists('status_components', 'id')], 'components.*.impact' => ['required', Rule::in(['none', 'degraded', 'partial_outage', 'major_outage', 'maintenance'])],
            'publish' => ['sometimes', 'boolean'],
        ]);
        $status = $d['kind'] === 'maintenance' ? (isset($d['started_at']) && now()->lt($d['started_at']) ? 'scheduled' : 'in_progress') : 'investigating';
        $incident = DB::transaction(function () use ($d, $status, $request) {
            $i = StatusIncident::query()->create(['title' => $d['title'], 'kind' => $d['kind'], 'status' => $status, 'impact' => $d['impact'], 'published' => (bool) ($d['publish'] ?? false),
                'started_at' => $d['started_at'] ?? now(), 'scheduled_end_at' => $d['scheduled_end_at'] ?? null, 'created_by' => $request->user()->id]);
            foreach (collect($d['components'])->unique('id') as $c) {
                DB::table('status_incident_components')->insert(['incident_id' => $i->id, 'component_id' => $c['id'], 'impact' => $d['kind'] === 'maintenance' ? 'maintenance' : $c['impact']]);
            }
            DB::table('status_incident_updates')->insert(['id' => strtolower((string) Str::ulid()), 'incident_id' => $i->id, 'status' => $status, 'body' => $d['message'], 'created_by' => $request->user()->id, 'created_at' => now()]);

            return $i;
        });
        $this->audit->record('status.incident.created', $incident, null, $incident->only(['title', 'kind', 'impact', 'published']), []);

        return ApiResponse::created($this->board->incident(DB::table('status_incidents')->find($incident->id)));
    }

    public function update(Request $request, string $incident): JsonResponse
    {
        $i = $this->board->find($incident) ?? throw ApiException::make('status.incident_not_found', 'Incident not found.', 404);
        $statuses = $i->kind === 'maintenance' ? ['scheduled', 'in_progress', 'completed'] : ['investigating', 'identified', 'monitoring', 'resolved'];
        $d = $request->validate(['status' => ['required', Rule::in($statuses)], 'message' => ['required', 'string', 'min:3', 'max:5000'], 'impact' => ['sometimes', Rule::in(['none', 'minor', 'major', 'critical'])], 'published' => ['sometimes', 'boolean']]);
        $closing = in_array($d['status'], ['resolved', 'completed'], true);
        DB::transaction(function () use ($i, $d, $closing, $request) {
            $i->forceFill(['status' => $d['status'], 'impact' => $d['impact'] ?? $i->impact, 'published' => $d['published'] ?? $i->published, 'resolved_at' => $closing ? ($i->resolved_at ?? now()) : null])->save();
            DB::table('status_incident_updates')->insert(['id' => strtolower((string) Str::ulid()), 'incident_id' => $i->id, 'status' => $d['status'], 'body' => $d['message'], 'created_by' => $request->user()->id, 'created_at' => now()]);
        });
        $this->audit->record('status.incident.updated', $i, null, ['status' => $d['status'], 'published' => $i->published], []);

        return ApiResponse::ok($this->board->incident(DB::table('status_incidents')->find($i->id)) + ['published' => (bool) $i->published]);
    }
}
