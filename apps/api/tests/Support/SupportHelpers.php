<?php

declare(strict_types=1);

use App\Modules\Identity\Models\StaffUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function supDept(string $slug = 'support'): string
{
    return (string) DB::table('support_departments')->where('slug', $slug)->value('id');
}

/** Targets for tests only (production targets are set by staff). */
function supSla(int $firstMinutes = 60, int $resolutionMinutes = 480): void
{
    foreach (['low', 'normal', 'high', 'urgent'] as $p) {
        DB::table('sla_policies')->updateOrInsert(['priority' => $p], ['id' => strtolower((string) Str::ulid()), 'name' => ucfirst($p), 'first_response_minutes' => $firstMinutes, 'resolution_minutes' => $resolutionMinutes, 'created_at' => now(), 'updated_at' => now()]);
    }
}

/** @return array<string,string> headers for the site-key protected public endpoints */
function supSite(array $extra = []): array
{
    return ['X-Site-Key' => 'test-site-key'] + $extra;
}

/** Headers for a bearer token; computed per request because each HTTP call must authenticate afresh. @return array<string,string> */
function H(string $token): array
{
    return test()->bearer($token);
}

/** A signed-in organisation owner. @return array{user: \App\Modules\Identity\Models\User, org: \App\Modules\Companies\Models\Organization, token: string} */
function supCustomer(): array
{
    [$user, $org] = test()->owner();

    return ['user' => $user, 'org' => $org, 'token' => test()->signIn($user)];
}

/** @return array{0: StaffUser, 1: string} the staff user and a full session token */
function supStaff(string $role = 'support'): array
{
    $s = test()->staff($role);

    return [$s, test()->staffToken($s)];
}
