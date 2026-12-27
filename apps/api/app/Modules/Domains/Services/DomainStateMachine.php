<?php

declare(strict_types=1);

namespace App\Modules\Domains\Services;

use App\Core\Exceptions\ApiException;
use Illuminate\Support\Facades\DB;

/**
 * Lifecycle of domains.status. Moves are validated; a registrar read-back (never a guess) drives them.
 *
 *  pending_registration ─► active ◄─► expiring ─► expired ─► redemption ─► pending_delete
 *  pending_transfer_in ──► active                     │           │
 *  active/expiring ─► transferred_out                 └───────────┴──► active (renewed or restored)
 */
final class DomainStateMachine
{
    /** @var array<string, list<string>> */
    public const MOVES = [
        'pending_registration' => ['active'],
        'pending_transfer_in' => ['active'],
        'active' => ['expiring', 'expired', 'transferred_out'],
        'expiring' => ['active', 'expired', 'transferred_out'],
        'expired' => ['active', 'redemption', 'expiring'],
        'redemption' => ['active', 'pending_delete'],
        'pending_delete' => [],
        'transferred_out' => [],
    ];

    public static function can(string $from, string $to): bool
    {
        return in_array($to, self::MOVES[$from] ?? [], true);
    }

    /** Returns false when already there; throws on an illegal move. */
    public static function move(string $domainId, string $to, string $why): bool
    {
        return DB::transaction(function () use ($domainId, $to, $why) {
            $d = DB::table('domains')->where('id', $domainId)->lockForUpdate()->first();
            if (! $d) {
                throw ApiException::make('domain.not_found', 'Domain not found.', 404);
            }
            if ($d->status === $to) {
                return false;
            }
            if (! self::can($d->status, $to)) {
                throw ApiException::make('domain.state_invalid', "A domain cannot move from {$d->status} to {$to} ({$why}).", 409);
            }
            DB::table('domains')->where('id', $domainId)->update(['status' => $to, 'updated_at' => now()]);

            return true;
        });
    }
}
