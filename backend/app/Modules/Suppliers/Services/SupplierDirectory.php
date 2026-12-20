<?php

namespace App\Modules\Suppliers\Services;

use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Suppliers\Models\Supplier;

/**
 * Entry point for other modules (Purchasing, Imports, Stock operations) that
 * need a supplier. They never query the suppliers table or check statuses
 * themselves: usable() is the single rule for "may this supplier be used for a
 * NEW document". Historical documents keep their supplier whatever its status.
 */
final class SupplierDirectory
{
    /**
     * @throws BusinessRuleViolation SUPPLIER_NOT_USABLE when the supplier is not active
     */
    public function usable(Supplier $supplier): Supplier
    {
        if (! $supplier->isUsableForPurchasing()) {
            throw new BusinessRuleViolation(
                "Supplier {$supplier->code} is {$supplier->status->label()} and cannot be used for new purchasing documents.",
                'SUPPLIER_NOT_USABLE',
                ['supplier_id' => ["The supplier must be active (currently: {$supplier->status->label()})."]],
            );
        }

        return $supplier;
    }

    /**
     * Finds an active supplier of the organisation by public id.
     *
     * @throws BusinessRuleViolation SUPPLIER_NOT_USABLE when it is not active
     */
    public function findUsable(int $organizationId, string $ulid): Supplier
    {
        $supplier = Supplier::query()
            ->where('organization_id', $organizationId)
            ->where('ulid', $ulid)
            ->firstOrFail();

        return $this->usable($supplier);
    }
}
