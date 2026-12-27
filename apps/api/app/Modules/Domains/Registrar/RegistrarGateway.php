<?php

declare(strict_types=1);

namespace App\Modules\Domains\Registrar;

use App\Modules\Providers\Models\ProviderAccount;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Public domain search. Routes each name to the registrar account that serves its TLD. Anything the registrar did not
 * confirm (no account, a manual TLD, an outage, a refusal) comes back as "unknown": never "available".
 */
final class RegistrarGateway implements Registrar
{
    public function name(): string
    {
        return 'gateway';
    }

    public function checkAvailability(array $domains): array
    {
        $out = [];
        foreach ($domains as $d) {
            $out[$d] = ['status' => 'unknown', 'premium' => false];
            $adapter = $this->adapterFor($d);
            if (! $adapter || ! ($adapter->capabilities()['check'] ?? false)) {
                continue;
            }
            try {
                $out[$d] = $adapter->check($d);
            } catch (Throwable) {
                // an outage, a rate limit or a refusal is not an answer
            }
        }

        return $out;
    }

    public function checkTransfer(string $domain): array
    {
        // Transfer eligibility is decided by the losing registrar and the registry; no adapter can confirm it ahead of time.
        return ['eligible' => null, 'reasons' => []];
    }

    public function connected(): bool
    {
        return DB::table('tlds')->where('active', true)->where('manual', false)->whereNotNull('registrar_account_id')->exists();
    }

    public static function adapterFor(string $fqdn): ?RegistrarAdapter
    {
        $tld = DB::table('tlds')->where('active', true)->where('manual', false)->whereNotNull('registrar_account_id')->get()
            ->sortByDesc(fn ($t) => strlen($t->tld))->first(fn ($t) => str_ends_with($fqdn, $t->tld));
        if (! $tld) {
            return null;
        }
        $account = ProviderAccount::query()->with('provider')->where('status', 'active')->find($tld->registrar_account_id);
        if (! $account || $account->provider?->type !== 'registrar' || ! RegistrarFactory::supports((string) $account->provider->adapter)) {
            return null;
        }

        return RegistrarFactory::for($account);
    }
}
