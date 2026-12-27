<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Core\Audit\AuditLogger;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\StaffUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/** Creates a staff account. There is no default administrator and no seeded password. */
final class CreateStaffUser extends Command
{
    protected $signature = 'nelsis:staff:create {email} {--name=} {--role=super-admin} {--password= : Omit to be prompted (recommended)}';

    protected $description = 'Create a staff (admin console) account. MFA enrolment is required at first sign-in.';

    public function handle(AuditLogger $audit): int
    {
        $email = Str::lower((string) $this->argument('email'));
        $name = (string) ($this->option('name') ?: $this->ask('Full name'));
        $password = (string) ($this->option('password') ?: $this->secret('Password (min 12 chars, mixed case, numbers)'));

        $v = Validator::make(compact('email', 'name', 'password'), [
            'email' => ['required', 'email', 'unique:staff_users,email'],
            'name' => ['required', 'max:120'],
            'password' => ['required', Password::defaults()],
        ]);
        if ($v->fails()) {
            foreach ($v->errors()->all() as $e) {
                $this->error($e);
            }

            return self::FAILURE;
        }
        $role = Role::query()->where(['guard' => 'staff', 'slug' => $this->option('role')])->first();
        if (! $role) {
            $this->error('Unknown staff role. Run the seeders first (php artisan db:seed).');

            return self::FAILURE;
        }

        $staff = StaffUser::query()->create(['name' => $name, 'email' => $email, 'password' => $password, 'status' => 'active']);
        $staff->roles()->attach($role->id);
        $audit->record('staff_user.role_assigned', $staff, null, ['role' => $role->slug], ['via' => 'console']);

        $this->info("Staff account {$email} created with role {$role->slug}. Two-factor enrolment is required at first sign-in.");

        return self::SUCCESS;
    }
}
