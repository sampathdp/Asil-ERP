<?php

namespace App\Modules\AccountsReceivable\Support;

use App\Modules\AccountsReceivable\Contracts\ReceivablesJournal;
use App\Modules\AccountsReceivable\Models\ReceivableEntry;

/** No general ledger exists: nothing is journalled and entries stay gl_status = pending. */
final class NullReceivablesJournal implements ReceivablesJournal
{
    public function record(ReceivableEntry $entry): void {}
}
