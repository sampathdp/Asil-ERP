<?php

namespace App\Modules\Inventory\Models\Concerns;

use LogicException;

/**
 * Ledger rows are never changed or removed; corrections are new postings.
 * MySQL triggers enforce the same rule for raw SQL.
 */
trait AppendOnly
{
    protected static function bootAppendOnly(): void
    {
        static::updating(fn () => throw new LogicException(static::class.' is append-only.'));
        static::deleting(fn () => throw new LogicException(static::class.' is append-only.'));
    }
}
