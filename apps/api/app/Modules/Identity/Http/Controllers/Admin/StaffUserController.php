<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers\Admin;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Services\MfaService;
use App\Modules\Identity\Services\SecurityNotifier;
use App\Modules\Identity\Services\SessionManager;
use App\Modules\Security\Services\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Staff account administration (permission staff.manage). New staff receive a link to set their own
 * password; nobody, including administrators, ever sees or sets another person's password.
 */
final class StaffUserController
{
    public function __construct(
        private readonly SessionManager $sessions,
        private readonly AuditLogger $audit,
        private readonly SecurityLog $security,
        private readonly TimePresenter $time,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $q = StaffUser::query()->with('roles')->orderBy('name')
            ->when($request->query('search'), fn ($q, $s) => $q->where(fn ($q) => $q->where('name', 'ilike', '%'.$s.'%')->orWhere('email', 'ilike', '%'.$s.'%')))
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s));

        return ApiResponse::ok($q->paginate(50)->through(fn (StaffUser $s) => $this->present($s)));
    }

    public function show(StaffUser $staffUser): JsonResponse
    {
        return ApiResponse::ok($this->present($staffUser->load('roles')) + [
            'active_sessions' => $this->sessions->list($staffUser, null)->count(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:320', Rule::unique('staff_users', 'email')],
            'role_ids' => ['required', 'array', 'min:1'],
            'role_ids.*' => ['string', Rule::exists('roles', 'id')->where('guard', 'staff')],
            'allowed_ips' => ['nullable', 'array', 'max:50'],
            'allowed_ips.*' => ['string', 'max:43', $this->cidrRule()],
            'timezone' => ['nullable', 'timezone:all'],
        ]);
        $this->guardSuperAdminGrant($request->user(), $data['role_ids']);

        $staff = DB::transaction(function () use ($data) {
            $staff = StaffUser::query()->create([
                'name' => $data['name'], 'email' => Str::lower($data['email']), 'password' => Str::random(64), 'has_password' => false,
                'status' => 'active', 'allowed_ips' => $data['allowed_ips'] ?? null, 'timezone' => $data['timezone'] ?? null,
            ]);
            $staff->roles()->sync($data['role_ids']);

            return $staff;
        });
        $this->audit->record('staff_user.roles_changed', $staff, [], ['roles' => Role::query()->whereKey($data['role_ids'])->pluck('slug')->all()]);
        Password::broker('staff')->sendResetLink(['email' => $staff->email]); // "set your password" link

        return ApiResponse::created($this->present($staff->load('roles')));
    }

    public function update(Request $request, StaffUser $staffUser): JsonResponse
    {
        /** @var StaffUser $actor */
        $actor = $request->user();
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(['active', 'suspended'])],
            'role_ids' => ['sometimes', 'array', 'min:1'],
            'role_ids.*' => ['string', Rule::exists('roles', 'id')->where('guard', 'staff')],
            'allowed_ips' => ['sometimes', 'nullable', 'array', 'max:50'],
            'allowed_ips.*' => ['string', 'max:43', $this->cidrRule()],
            'timezone' => ['sometimes', 'nullable', 'timezone:all'],
        ]);
        $self = $actor->id === $staffUser->id;
        if ($self && (isset($data['status']) || isset($data['role_ids']) || array_key_exists('allowed_ips', $data))) {
            throw ApiException::make('staff.cannot_modify_self', 'You cannot change your own status, roles or IP restrictions. Ask another administrator.', 403);
        }
        if (isset($data['role_ids'])) {
            $this->guardSuperAdminGrant($actor, $data['role_ids']);
            $this->guardLastSuperAdmin($staffUser, $data['role_ids']);
        }
        if (($data['status'] ?? null) === 'suspended') {
            $this->guardLastSuperAdmin($staffUser, []);
        }

        DB::transaction(function () use ($staffUser, $data) {
            $before = $staffUser->roles()->pluck('slug')->all();
            $staffUser->update(collect($data)->except('role_ids')->all());
            if (isset($data['role_ids'])) {
                $staffUser->roles()->sync($data['role_ids']);
                $this->audit->record('staff_user.roles_changed', $staffUser, ['roles' => $before], ['roles' => $staffUser->roles()->pluck('slug')->all()]);
            }
        });
        if (($data['status'] ?? null) === 'suspended') {
            $n = $this->sessions->revokeAll($staffUser, includeApi: true);
            $this->security->event('staff.suspended', $staffUser, $request, 'warning', ['by' => $actor->id, 'sessions_revoked' => $n]);
        }

        return ApiResponse::ok($this->present($staffUser->fresh()->load('roles')));
    }

    public function revokeSessions(Request $request, StaffUser $staffUser): JsonResponse
    {
        $n = $this->sessions->revokeAll($staffUser, includeApi: true);
        $this->security->event('staff.sessions_revoked_by_admin', $staffUser, $request, 'warning', ['by' => $request->user()->id, 'count' => $n]);

        return ApiResponse::ok(['revoked' => $n]);
    }

    /** Clears another staff member's MFA (lost device). They must enrol again at next sign-in. */
    public function resetMfa(Request $request, StaffUser $staffUser, MfaService $mfa, SecurityNotifier $notifier): JsonResponse
    {
        if ($request->user()->id === $staffUser->id) {
            throw ApiException::make('staff.cannot_modify_self', 'Another administrator must reset your two-factor authentication.', 403);
        }
        $mfa->clear($staffUser);
        $n = $this->sessions->revokeAll($staffUser, includeApi: true);
        $this->security->event('staff.mfa_reset_by_admin', $staffUser, $request, 'critical', ['by' => $request->user()->id, 'sessions_revoked' => $n]);
        $notifier->send($staffUser, 'mfa_reset');

        return ApiResponse::ok(['mfa_enabled' => false, 'sessions_revoked' => $n]);
    }

    /** @return array<string, mixed> */
    private function present(StaffUser $s): array
    {
        return [
            'id' => $s->id, 'name' => $s->name, 'email' => $s->email, 'status' => $s->status,
            'mfa_enabled' => $s->hasMfaEnabled(), 'password_set' => $s->has_password,
            'roles' => $s->roles->map(fn (Role $r) => ['id' => $r->id, 'slug' => $r->slug, 'name' => $r->name])->values(),
            'allowed_ips' => $s->allowed_ips ?? [],
            'locked' => $s->locked_until?->isFuture() ?? false,
            'last_login_at' => $s->last_login_at ? $this->time->iso($s->last_login_at) : null,
            'created_at' => $s->created_at ? $this->time->iso($s->created_at) : null,
        ];
    }

    /** Only a super-admin can grant the super-admin role. */
    private function guardSuperAdminGrant(StaffUser $actor, array $roleIds): void
    {
        $grantsSuper = Role::query()->whereKey($roleIds)->where('slug', 'super-admin')->exists();
        if ($grantsSuper && ! $actor->roles()->where('slug', 'super-admin')->exists()) {
            throw ApiException::make('staff.cannot_grant_super_admin', 'Only a super administrator can grant that role.', 403);
        }
    }

    /** The platform always keeps at least one active super-admin. */
    private function guardLastSuperAdmin(StaffUser $target, array $newRoleIds): void
    {
        $superId = Role::query()->where(['guard' => 'staff', 'slug' => 'super-admin'])->value('id');
        if (! $target->roles()->whereKey($superId)->exists() || in_array($superId, $newRoleIds, true)) {
            return;
        }
        $others = StaffUser::query()->where('status', 'active')->whereKeyNot($target->id)
            ->whereHas('roles', fn ($q) => $q->whereKey($superId))->count();
        if ($others === 0) {
            throw ApiException::make('staff.last_super_admin', 'This is the last active super administrator.', 409);
        }
    }

    private function cidrRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) {
            [$ip, $bits] = array_pad(explode('/', (string) $value, 2), 2, null);
            $max = str_contains((string) $ip, ':') ? 128 : 32;
            if (! filter_var($ip, FILTER_VALIDATE_IP) || ($bits !== null && (! ctype_digit($bits) || (int) $bits > $max))) {
                $fail('Enter an IP address or CIDR range such as 203.0.113.0/24.');
            }
        };
    }
}
