<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers\Admin;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Identity\Models\Permission;
use App\Modules\Identity\Models\Role;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Staff roles and their permissions (RBAC). The super-admin role always holds every permission. */
final class RoleController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function permissions(): JsonResponse
    {
        return ApiResponse::ok(Permission::query()->orderBy('module')->orderBy('name')->get(['id', 'name', 'module', 'description']));
    }

    public function index(): JsonResponse
    {
        return ApiResponse::ok(Role::query()->where('guard', 'staff')->withCount(['permissions'])->with('permissions:id,name')->orderBy('name')->get()
            ->map(fn (Role $r) => [
                'id' => $r->id, 'slug' => $r->slug, 'name' => $r->name, 'description' => $r->description, 'is_system' => $r->is_system,
                'permissions' => $r->permissions->pluck('name')->sort()->values(),
                'staff_count' => DB::table('staff_role')->where('role_id', $r->id)->count(),
            ]));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'slug' => ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9-]*$/', Rule::unique('roles', 'slug')->where('guard', 'staff')],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'permissions' => ['required', 'array', 'min:1'],
            'permissions.*' => ['string', Rule::exists('permissions', 'name')],
        ]);
        $role = DB::transaction(function () use ($data) {
            $role = Role::query()->create(['guard' => 'staff', 'slug' => $data['slug'], 'name' => $data['name'], 'description' => $data['description'] ?? null, 'is_system' => false]);
            $role->permissions()->sync(Permission::query()->whereIn('name', $data['permissions'])->pluck('id'));

            return $role;
        });
        $this->audit->record('role.permissions_changed', $role, [], ['permissions' => $data['permissions']]);

        return ApiResponse::created(['id' => $role->id, 'slug' => $role->slug]);
    }

    public function update(Request $request, Role $role): JsonResponse
    {
        $this->staffRole($role);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'permissions' => ['sometimes', 'array', 'min:1'],
            'permissions.*' => ['string', Rule::exists('permissions', 'name')],
        ]);
        if ($role->slug === 'super-admin' && isset($data['permissions'])) {
            throw ApiException::make('role.super_admin_locked', 'The super administrator role always has every permission.', 409);
        }
        DB::transaction(function () use ($role, $data) {
            $role->update(collect($data)->only(['name', 'description'])->all());
            if (isset($data['permissions'])) {
                $before = $role->permissions()->pluck('name')->all();
                $role->permissions()->sync(Permission::query()->whereIn('name', $data['permissions'])->pluck('id'));
                $this->audit->record('role.permissions_changed', $role, ['permissions' => $before], ['permissions' => $data['permissions']]);
            }
        });

        return ApiResponse::ok(['id' => $role->id, 'slug' => $role->slug]);
    }

    public function destroy(Role $role): JsonResponse
    {
        $this->staffRole($role);
        if ($role->is_system) {
            throw ApiException::make('role.system', 'Built-in roles cannot be deleted.', 409);
        }
        if (DB::table('staff_role')->where('role_id', $role->id)->exists()) {
            throw ApiException::make('role.in_use', 'Remove this role from all staff before deleting it.', 409);
        }
        $role->delete();

        return ApiResponse::noContent();
    }

    private function staffRole(Role $role): void
    {
        if ($role->guard !== 'staff') {
            throw ApiException::make('role.not_found', 'Role not found.', 404);
        }
    }
}
