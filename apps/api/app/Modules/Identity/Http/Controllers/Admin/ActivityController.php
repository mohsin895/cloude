<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers\Admin;

use App\Core\Audit\AuditLog;
use App\Core\Http\ApiResponse;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Identity\Models\StaffUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Staff activity log (permission audit.view): every audited change and every staff write request. */
final class ActivityController
{
    public function __invoke(Request $request, TimePresenter $time): JsonResponse
    {
        $request->validate([
            'staff_id' => ['sometimes', 'string', 'size:26'],
            'event' => ['sometimes', 'string', 'max:120'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
        ]);
        $staffType = (new StaffUser)->getMorphClass();
        $page = AuditLog::query()
            ->where('actor_type', $staffType)
            ->when($request->query('staff_id'), fn ($q, $id) => $q->where('actor_id', $id))
            ->when($request->query('event'), fn ($q, $e) => $q->where('event', 'like', str_replace('*', '%', $e)))
            ->when($request->query('from'), fn ($q, $d) => $q->where('created_at', '>=', $d))
            ->when($request->query('to'), fn ($q, $d) => $q->where('created_at', '<=', $d))
            ->orderByDesc('created_at')->paginate(50);
        $names = StaffUser::query()->whereKey(collect($page->items())->pluck('actor_id')->unique())->pluck('name', 'id');

        return ApiResponse::ok($page->through(fn (AuditLog $l) => [
            'id' => $l->id, 'event' => $l->event, 'staff_id' => $l->actor_id, 'staff_name' => $names[$l->actor_id] ?? null,
            'subject_type' => $l->auditable_type, 'subject_id' => $l->auditable_id,
            'old_values' => $l->old_values, 'new_values' => $l->new_values, 'context' => $l->context,
            'ip' => $l->getAttribute('ip'), 'request_id' => $l->getAttribute('request_id'), 'at' => $time->iso($l->created_at),
        ]));
    }
}
