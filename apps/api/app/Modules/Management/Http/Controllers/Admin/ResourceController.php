<?php

declare(strict_types=1);

namespace App\Modules\Management\Http\Controllers\Admin;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Management\Models\ReportExport;
use App\Modules\Management\Services\ResourceRegistry;
use App\Modules\Portal\Services\ListQuery;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One controller for the record types described in ResourceRegistry: list (search, filter, sort, paginate, CSV), read, create,
 * update and delete. Permissions come from the definition, not from the URL, and every write goes through the model so the
 * audit trail records it.
 */
final class ResourceController
{
    public function index(Request $request, string $resource): JsonResponse|StreamedResponse
    {
        [$def, $staff] = $this->resolve($request, $resource, 'view');
        /** @var class-string<Model> $model */
        $model = $def['model'];
        $q = $model::query();
        if ($term = trim((string) $request->query('q'))) {
            $q->where(function ($w) use ($def, $term) {
                foreach ($def['search'] as $col) {
                    $w->orWhere($col, 'ilike', ListQuery::like($term));
                }
            });
        }
        foreach (array_keys($def['filters']) as $f) {
            if ($v = $request->query($f)) {
                $q->whereIn($f, explode(',', (string) $v));
            }
        }
        ListQuery::sort($q, $request, $def['sort'], $def['default_sort']);
        if (ListQuery::wantsCsv($request)) {
            if (! $staff->hasPermission('reports.export')) {
                throw ApiException::make('auth.permission_denied', 'Missing permission: reports.export.', 403);
            }
            $cols = $def['columns'];
            $count = (clone $q)->count();
            ReportExport::query()->create(['report' => 'resource:'.$resource, 'format' => 'csv', 'filters' => $request->query(), 'row_count' => min($count, ListQuery::CSV_LIMIT), 'staff_user_id' => $staff->id]);

            return ListQuery::csv($resource, array_column($cols, 'label'), $q->limit(ListQuery::CSV_LIMIT)->get()->map(fn ($m) => array_map(fn ($c) => $this->cell(data_get($m->toArray(), $c['key'])), $cols)));
        }
        $page = $q->paginate(ListQuery::perPage($request));

        return ApiResponse::ok(['rows' => collect($page->items())->map(fn ($m) => $this->row($m, $def))->all(), 'schema' => $this->schema($def, $staff)],
            ['pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]]);
    }

    public function show(Request $request, string $resource, string $id): JsonResponse
    {
        [$def, $staff] = $this->resolve($request, $resource, 'view');
        $m = $def['model']::query()->findOrFail($id);

        return ApiResponse::ok(['row' => $this->row($m, $def, true), 'schema' => $this->schema($def, $staff)]);
    }

    public function store(Request $request, string $resource): JsonResponse
    {
        [$def] = $this->resolve($request, $resource, 'manage');
        if (! ($def['create'] ?? false)) {
            throw ApiException::make('resource.read_only', 'Records of this type cannot be created here.', 405);
        }
        $m = new $def['model'];
        $this->fill($m, $def, $request, null);

        return ApiResponse::created(['row' => $this->row($m->refresh(), $def, true)]);
    }

    public function update(Request $request, string $resource, string $id): JsonResponse
    {
        [$def] = $this->resolve($request, $resource, 'manage');
        $m = $def['model']::query()->findOrFail($id);
        $this->fill($m, $def, $request, $id);

        return ApiResponse::ok(['row' => $this->row($m->refresh(), $def, true)]);
    }

    public function destroy(Request $request, string $resource, string $id): JsonResponse
    {
        [$def] = $this->resolve($request, $resource, 'manage');
        if (! ($def['delete'] ?? false)) {
            throw ApiException::make('resource.read_only', 'Records of this type cannot be deleted here.', 405);
        }
        $def['model']::query()->findOrFail($id)->delete();

        return ApiResponse::ok(['deleted' => true]);
    }

    /** @return array{0: array<string, mixed>, 1: StaffUser} */
    private function resolve(Request $request, string $resource, string $need): array
    {
        $def = ResourceRegistry::all()[$resource] ?? throw ApiException::make('resource.unknown', 'Unknown record type.', 404);
        $staff = $request->user();
        if (! $staff instanceof StaffUser || ! $staff->hasPermission($def[$need])) {
            throw ApiException::make('auth.permission_denied', "Missing permission: {$def[$need]}.", 403);
        }

        return [$def, $staff];
    }

    /** @param  array<string, mixed>  $def */
    private function fill(Model $m, array $def, Request $request, ?string $id): void
    {
        $rules = [];
        foreach ($def['fields'] as $f) {
            $rules[str_replace('.', '_dot_', $f['name'])] = array_map(fn ($r) => is_string($r) ? str_replace(',{id}', $id ? ','.$id : '', $r) : $r, $f['rules']);
        }
        // Dotted names travel flat in the request ("seo.title") and are validated under a safe alias.
        $input = [];
        foreach ($def['fields'] as $f) {
            if ($request->has($f['name']) || array_key_exists($f['name'], $request->all())) {
                $input[str_replace('.', '_dot_', $f['name'])] = $request->input($f['name']);
            } elseif (str_contains($f['name'], '.') && Arr::has($request->all(), $f['name'])) {
                $input[str_replace('.', '_dot_', $f['name'])] = Arr::get($request->all(), $f['name']);
            }
        }
        if (! $id) {
            foreach ($def['fields'] as $f) {
                if (($f['required'] ?? false) && ! array_key_exists(str_replace('.', '_dot_', $f['name']), $input)) {
                    $input[str_replace('.', '_dot_', $f['name'])] = null;
                }
            }
        }
        $rulesPresent = $id ? array_intersect_key($rules, $input) : $rules;
        $valid = Validator::make($input, $rulesPresent)->validate();
        foreach ($valid as $alias => $value) {
            $name = str_replace('_dot_', '.', $alias);
            $value = $value === '' ? null : $value;
            if (str_contains($name, '.')) {
                [$col, $path] = explode('.', $name, 2);
                $json = (array) ($m->getAttribute($col) ?? []);
                Arr::set($json, $path, $value);
                $m->setAttribute($col, array_filter($json, fn ($v) => $v !== null && $v !== ''));
            } else {
                $m->setAttribute($name, $value);
            }
        }
        // A published page or post must have a publish time (the database requires it).
        if (in_array('published_at', $m->getFillable(), true) && $m->getAttribute('status') === 'published' && $m->getAttribute('published_at') === null) {
            $m->setAttribute('published_at', now());
        }
        $m->save();
    }

    /**
     * @param  array<string, mixed>  $def
     * @return array<string, mixed>
     */
    private function row(Model $m, array $def, bool $detail = false): array
    {
        $a = $m->toArray();
        $out = ['id' => $m->getKey()];
        foreach (array_merge($def['columns'], array_map(fn ($f) => ['key' => $f['name']], $def['fields']), $detail ? ($def['readonly'] ?? []) : []) as $c) {
            $out[$c['key']] = data_get($a, $c['key']);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $def
     * @return array<string, mixed>
     */
    private function schema(array $def, StaffUser $staff): array
    {
        return ['label' => $def['label'], 'columns' => $def['columns'], 'fields' => array_map(fn ($f) => Arr::except($f, ['rules']), $def['fields']), 'readonly' => $def['readonly'] ?? [],
            'filters' => array_map(fn ($v) => $v === null ? null : array_values($v), $def['filters']), 'sort' => array_keys($def['sort']), 'default_sort' => $def['default_sort'],
            'can_create' => ($def['create'] ?? false) && $staff->hasPermission($def['manage']), 'can_edit' => $staff->hasPermission($def['manage']), 'can_delete' => ($def['delete'] ?? false) && $staff->hasPermission($def['manage']),
            'can_export' => $staff->hasPermission('reports.export')];
    }

    private function cell(mixed $v): string|int|float|null
    {
        return is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (is_bool($v) ? ($v ? 'yes' : 'no') : $v);
    }
}
