<?php

namespace App\Modules\AccountsReceivable\Contracts;

use App\Modules\AccountsReceivable\Models\ReceivableEntry;

/**
 * Integration point for a general ledger (ADR-060). The ERP has no chart of
 * accounts, journal engine or financial periods yet, so the bound
 * implementation (NullReceivablesJournal) records nothing and every
 * subledger entry keeps gl_status = 'pending'. A future GL module binds an
 * implementation that builds a balanced, immutable journal for the entry
 * from approved account mappings, and checks the accounting period.
 */
interface ReceivablesJournal
{
    public function record(ReceivableEntry $entry): void;
}
