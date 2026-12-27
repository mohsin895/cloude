<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers\Admin;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Support\Models\CannedResponse;
use App\Modules\Support\Models\SlaPolicy;
use App\Modules\Support\Models\SpamRule;
use App\Modules\Support\Models\SupportCategory;
use App\Modules\Support\Models\SupportDepartment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Departments, categories, who answers for which department, SLA targets, canned replies and spam rules. */
final class SupportConfigAdminController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function show(): JsonResponse
    {
        return ApiResponse::ok([
            'departments' => SupportDepartment::query()->orderBy('sort')->get()->map(fn ($d) => ['id' => $d->id, 'slug' => $d->slug, 'name' => $d->name, 'email' => $d->email, 'active' => (bool) $d->active, 'sort' => (int) $d->sort,
                'staff' => DB::table('support_department_staff as ds')->join('staff_users as s', 's.id', '=', 'ds.staff_user_id')->where('ds.department_id', $d->id)->get(['s.id', 's.name', 'ds.lead'])->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'lead' => (bool) $s->lead])]),
            'categories' => SupportCategory::query()->orderBy('sort')->get(['id', 'department_id', 'slug', 'name', 'active', 'sort']),
            'sla_policies' => SlaPolicy::query()->orderByRaw("array_position(array['urgent','high','normal','low']::varchar[], priority::varchar)")->get(['id', 'name', 'priority', 'first_response_minutes', 'resolution_minutes']),
            'canned_responses' => CannedResponse::query()->orderBy('title')->get(['id', 'department_id', 'title', 'body']),
            'spam_rules' => SpamRule::query()->orderBy('kind')->orderBy('pattern')->get(['id', 'kind', 'pattern', 'weight', 'active']),
            'staff' => DB::table('staff_users')->where('status', 'active')->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function saveDepartment(Request $request, ?string $department = null): JsonResponse
    {
        $d = $request->validate([
            'slug' => ['required', 'string', 'regex:/^[a-z0-9-]{2,40}$/', Rule::unique('support_departments', 'slug')->ignore($department)], 'name' => ['required', 'string', 'max:120'],
            'email' => ['sometimes', 'nullable', 'email:rfc', 'max:320'], 'active' => ['sometimes', 'boolean'], 'sort' => ['sometimes', 'integer', 'between:0,1000'],
            'staff' => ['sometimes', 'array', 'max:100'], 'staff.*.id' => ['required', 'string', Rule::exists('staff_users', 'id')], 'staff.*.lead' => ['sometimes', 'boolean'],
        ]);
        $model = $department ? SupportDepartment::query()->findOrFail($department) : new SupportDepartment;
        $old = $model->exists ? $model->only(['slug', 'name', 'active']) : null;
        DB::transaction(function () use ($model, $d) {
            $model->fill(collect($d)->only(['slug', 'name', 'email', 'active', 'sort'])->all())->save();
            if (array_key_exists('staff', $d)) {
                DB::table('support_department_staff')->where('department_id', $model->id)->delete();
                foreach (collect($d['staff'])->unique('id') as $s) {
                    DB::table('support_department_staff')->insert(['department_id' => $model->id, 'staff_user_id' => $s['id'], 'lead' => (bool) ($s['lead'] ?? false)]);
                }
            }
        });
        $this->audit->record('support.department.saved', $model, $old, $model->only(['slug', 'name', 'active']), []);

        return $this->show();
    }

    public function saveCategory(Request $request, ?string $category = null): JsonResponse
    {
        $d = $request->validate([
            'department_id' => ['required', 'string', Rule::exists('support_departments', 'id')], 'slug' => ['required', 'string', 'regex:/^[a-z0-9-]{2,60}$/', Rule::unique('support_categories', 'slug')->ignore($category)],
            'name' => ['required', 'string', 'max:120'], 'active' => ['sometimes', 'boolean'], 'sort' => ['sometimes', 'integer', 'between:0,1000'],
        ]);
        $model = $category ? SupportCategory::query()->findOrFail($category) : new SupportCategory;
        $model->fill($d)->save();
        $this->audit->record('support.category.saved', $model, null, $model->only(['slug', 'name', 'active']), []);

        return $this->show();
    }

    /** Targets are a business decision; there is one row per priority. Business hours are not modelled: clocks run 24x7. */
    public function saveSla(Request $request, string $priority): JsonResponse
    {
        abort_unless(in_array($priority, ['low', 'normal', 'high', 'urgent'], true), 404);
        $d = $request->validate(['name' => ['required', 'string', 'max:120'], 'first_response_minutes' => ['required', 'integer', 'between:1,43200'], 'resolution_minutes' => ['required', 'integer', 'between:1,129600']]);
        if ($d['resolution_minutes'] < $d['first_response_minutes']) {
            throw ApiException::make('sla.invalid', 'Resolution time cannot be shorter than first response time.', 422);
        }
        $model = SlaPolicy::query()->firstOrNew(['priority' => $priority]);
        $old = $model->exists ? $model->only(['first_response_minutes', 'resolution_minutes']) : null;
        $model->fill($d)->save();
        $this->audit->record('support.sla.saved', $model, $old, $model->only(['priority', 'first_response_minutes', 'resolution_minutes']), []);

        return $this->show();
    }

    public function saveCanned(Request $request, ?string $canned = null): JsonResponse
    {
        $d = $request->validate(['department_id' => ['sometimes', 'nullable', 'string', Rule::exists('support_departments', 'id')], 'title' => ['required', 'string', 'max:160'], 'body' => ['required', 'string', 'max:5000']]);
        $model = $canned ? CannedResponse::query()->findOrFail($canned) : new CannedResponse(['created_by' => $request->user()->id]);
        $model->fill($d)->save();

        return $this->show();
    }

    public function deleteCanned(string $canned): JsonResponse
    {
        CannedResponse::query()->findOrFail($canned)->delete();

        return $this->show();
    }

    public function saveSpamRule(Request $request, ?string $rule = null): JsonResponse
    {
        $d = $request->validate(['kind' => ['required', Rule::in(['term', 'email', 'domain'])], 'pattern' => ['required', 'string', 'max:200'], 'weight' => ['required', 'integer', 'between:1,10'], 'active' => ['sometimes', 'boolean']]);
        $d['pattern'] = mb_strtolower(trim($d['pattern']));
        $model = $rule ? SpamRule::query()->findOrFail($rule) : new SpamRule;
        $model->fill($d)->save();
        $this->audit->record('support.spam_rule.saved', $model, null, $model->only(['kind', 'pattern', 'weight']), []);

        return $this->show();
    }

    public function deleteSpamRule(string $rule): JsonResponse
    {
        SpamRule::query()->findOrFail($rule)->delete();

        return $this->show();
    }
}
