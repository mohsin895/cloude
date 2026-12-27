<?php

declare(strict_types=1);

namespace App\Modules\Management\Http\Controllers\Admin;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Management\Models\ReportExport;
use App\Modules\Management\Services\KpiService;
use App\Modules\Management\Services\Reports\ReportCatalog;
use App\Modules\Management\Services\SettingsRegistry;
use App\Modules\Portal\Services\ListQuery;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The management dashboard and the report catalogue (view in the console, export as CSV). */
final class DashboardController
{
    public function __construct(private readonly KpiService $kpi, private readonly AuditLogger $audit) {}

    public function dashboard(Request $request): JsonResponse
    {
        $days = (int) ($request->query('days') ?: SettingsRegistry::int('management', 'dashboard_days'));

        return ApiResponse::ok($this->kpi->dashboard($days));
    }

    public function reports(Request $request): JsonResponse
    {
        /** @var StaffUser $staff */
        $staff = $request->user();
        $out = [];
        foreach (ReportCatalog::all() as $key => $r) {
            if ($staff->hasPermission($r['permission'])) {
                $out[] = ['key' => $key, 'label' => $r['label'], 'group' => $r['group'], 'description' => $r['description'], 'columns' => $r['columns'],
                    'filters' => ['date' => $r['date'] !== null, 'status' => $r['status'] !== null, 'currency' => $r['currency'] !== null]];
            }
        }

        return ApiResponse::ok(['reports' => $out, 'can_export' => $staff->hasPermission('reports.export'),
            'recent_exports' => $staff->hasPermission('reports.export') ? ReportExport::query()->latest()->limit(10)->get(['id', 'report', 'format', 'row_count', 'staff_user_id', 'created_at']) : []]);
    }

    public function report(Request $request, string $report): JsonResponse|StreamedResponse
    {
        /** @var StaffUser $staff */
        $staff = $request->user();
        $def = ReportCatalog::all()[$report] ?? throw ApiException::make('report.unknown', 'Unknown report.', 404);
        if (! $staff->hasPermission($def['permission'])) {
            throw ApiException::make('auth.permission_denied', "Missing permission: {$def['permission']}.", 403);
        }
        $q = $def['query']();
        $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'status' => ['nullable', 'string', 'max:120'], 'currency' => ['nullable', 'string', 'size:3'], 'q' => ['nullable', 'string', 'max:100']]);
        if ($def['date'] && $request->query('from')) {
            $q->where($def['date'], '>=', CarbonImmutable::parse((string) $request->query('from'))->startOfDay());
        }
        if ($def['date'] && $request->query('to')) {
            $q->where($def['date'], '<=', CarbonImmutable::parse((string) $request->query('to'))->endOfDay());
        }
        if ($def['status'] && $request->query('status')) {
            $q->whereIn($def['status'], explode(',', (string) $request->query('status')));
        }
        if ($def['currency'] && $request->query('currency')) {
            $q->where($def['currency'], strtoupper((string) $request->query('currency')));
        }
        if ($term = trim((string) $request->query('q'))) {
            $q->where(function ($w) use ($def, $term) {
                foreach ($def['search'] as $col) {
                    $w->orWhereRaw($col.' ilike ?', [ListQuery::like($term)]);
                }
            });
        }
        $q->orderByRaw($def['order']);
        $cols = $def['columns'];

        if (ListQuery::wantsCsv($request)) {
            if (! $staff->hasPermission('reports.export')) {
                throw ApiException::make('auth.permission_denied', 'Missing permission: reports.export.', 403);
            }
            $rows = $q->limit(ListQuery::CSV_LIMIT)->get();
            ReportExport::query()->create(['report' => $report, 'format' => 'csv', 'filters' => $request->query(), 'row_count' => $rows->count(), 'staff_user_id' => $staff->id]);
            $this->audit->record('report.exported', null, null, ['report' => $report, 'rows' => $rows->count()], [], $staff);

            return ListQuery::csv('report-'.$report, array_column($cols, 'label'), $rows->map(fn ($r) => array_map(fn ($c) => $this->cell($r->{$c['key']} ?? null), $cols)));
        }
        $page = $q->paginate(ListQuery::perPage($request));

        return ApiResponse::ok(['columns' => $cols, 'rows' => collect($page->items())->map(fn ($r) => array_merge(['id' => $r->id ?? null], array_combine(array_column($cols, 'key'), array_map(fn ($c) => $this->cell($r->{$c['key']} ?? null), $cols))))->all()],
            ['pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]]);
    }

    private function cell(mixed $v): string|int|float|null
    {
        return is_bool($v) ? ($v ? 'yes' : 'no') : $v;
    }
}
