<?php

declare(strict_types=1);

namespace App\Core\Database\Concerns;

use LogicException;

/**
 * Application-level guard for append-only tables. The database enforces the same rule with a trigger
 * (nelsis_make_append_only), so raw queries cannot bypass it either. Corrections are new rows
 * (reversing entries), never edits.
 */
trait AppendOnly
{
    public static function bootAppendOnly(): void
    {
        static::updating(fn () => throw new LogicException(static::class.' is append-only and cannot be updated.'));
        static::deleting(fn () => throw new LogicException(static::class.' is append-only and cannot be deleted.'));
    }
}
