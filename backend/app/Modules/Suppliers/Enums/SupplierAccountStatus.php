<?php

namespace App\Modules\Suppliers\Enums;

/**
 * pending   - created at approval; the supplier is not active yet, nothing can be posted.
 * open      - the supplier is active.
 * suspended - the supplier is inactive: new purchase invoices are refused,
 *             settlements and corrections of existing payables still post.
 */
enum SupplierAccountStatus: string
{
    case Pending = 'pending';
    case Open = 'open';
    case Suspended = 'suspended';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending activation',
            self::Open => 'Open',
            self::Suspended => 'Suspended',
        };
    }
}
