<?php

declare(strict_types=1);

namespace App\Modules\Management\Http\Controllers\Admin;

use App\Core\Http\ApiResponse;
use App\Modules\Portal\Services\ListQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Manual provisioning queue: every service that is waiting for a person (no automation for its plan) or whose automated
 * set-up failed, with its order, so staff can open the order and complete, fail or retry the item there. Nothing is
 * completed from this list: completion needs the order screen's confirmation of what was actually set up.
 */
final class ProvisioningQueueController
{
    public function index(Request $request): JsonResponse
    {
        $mode = (string) $request->query('mode', 'manual');
        $q = DB::table('provisioning_jobs as j')->join('services as s', 's.id', '=', 'j.service_id')->join('organizations as o', 'o.id', '=', 's.organization_id')
            ->leftJoin('order_item_services as ois', 'ois.service_id', '=', 's.id')->leftJoin('order_items as oi', 'oi.id', '=', 'ois.order_item_id')->leftJoin('orders as ord', 'ord.id', '=', 'oi.order_id')
            ->leftJoin('plans as pl', 'pl.id', '=', 's.plan_id')
            ->when($mode === 'manual', fn ($w) => $w->where('j.status', 'queued')->whereRaw("j.response->>'mode' = 'manual'"))
            ->when($mode === 'failed', fn ($w) => $w->whereIn('j.status', ['failed', 'dead']))
            ->when(trim((string) $request->query('q')), fn ($w, $t) => $w->where(fn ($x) => $x->where('o.name', 'ilike', ListQuery::like($t))->orWhere('s.label', 'ilike', ListQuery::like($t))->orWhere('ord.number', 'ilike', ListQuery::like($t))))
            ->selectRaw('j.id, j.action, j.status, j.attempts, left(j.error, 300) as error, j.created_at, j.updated_at, s.id as service_id, s.label as service, s.status as service_status, o.name as organization, o.id as organization_id,
                ord.id as order_id, ord.number as order_number, pl.name as plan, extract(epoch from (now() - j.created_at))::int as waiting_seconds');
        ListQuery::sort($q, $request, ['created_at' => 'j.created_at', 'organization' => 'o.name', 'status' => 'j.status'], 'created_at');
        $page = $q->paginate(ListQuery::perPage($request));

        return ApiResponse::ok($page->items(), ['pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
            'counts' => ['manual' => DB::table('provisioning_jobs')->where('status', 'queued')->whereRaw("response->>'mode' = 'manual'")->count(), 'failed' => DB::table('provisioning_jobs')->whereIn('status', ['failed', 'dead'])->count()]]);
    }
}
