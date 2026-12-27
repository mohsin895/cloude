<?php

declare(strict_types=1);

namespace App\Modules\Compute\Services;

use App\Modules\Servers\Models\Server;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One-time secrets (root passwords from the provider). Stored encrypted, shown once to the owner, then
 * erased; unrevealed ones are erased when they expire. Never written to logs or operation results.
 */
final class ComputeSecrets
{
    public function store(Server $server, string $kind, string $value): void
    {
        DB::table('compute_secrets')->where(['server_id' => $server->id, 'kind' => $kind])->whereNull('revealed_at')->delete();
        DB::table('compute_secrets')->insert(['id' => strtolower((string) Str::ulid()), 'server_id' => $server->id, 'kind' => $kind, 'value' => Crypt::encryptString($value),
            'expires_at' => now()->addHours((int) config('nelsis.compute.secret_ttl_hours', 168)), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function pending(Server $server, string $kind = 'root_password'): bool
    {
        return DB::table('compute_secrets')->where(['server_id' => $server->id, 'kind' => $kind])->whereNull('revealed_at')->where('expires_at', '>', now())->exists();
    }

    /** Returns the value once and erases it. */
    public function reveal(Server $server, string $kind = 'root_password'): ?string
    {
        return DB::transaction(function () use ($server, $kind) {
            $row = DB::table('compute_secrets')->where(['server_id' => $server->id, 'kind' => $kind])->whereNull('revealed_at')->where('expires_at', '>', now())->orderByDesc('created_at')->lockForUpdate()->first();
            if (! $row || $row->value === null) {
                return null;
            }
            $value = Crypt::decryptString($row->value);
            DB::table('compute_secrets')->where('id', $row->id)->update(['value' => null, 'revealed_at' => now(), 'updated_at' => now()]);
            if ($kind === 'root_password') {
                $server->forceFill(['root_password_delivered_at' => now()])->save();
            }

            return $value;
        });
    }

    public function purgeExpired(): int
    {
        return DB::table('compute_secrets')->whereNull('revealed_at')->where('expires_at', '<=', now())->update(['value' => null, 'revealed_at' => now(), 'updated_at' => now()]);
    }
}
