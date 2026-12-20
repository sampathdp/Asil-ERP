<?php

namespace App\Modules\Shared\Contracts;

/**
 * Supplies the approved exchange-rate snapshot a goods receipt may be valued
 * with when its purchase order is not in the organisation base currency
 * (ADR-049). Purchasing depends on this contract only; the Imports module
 * implements it from the rate stored on the linked import shipment.
 */
interface ReceiptExchangeRates
{
    /**
     * Units of base currency per one unit of $currencyCode, as a decimal
     * string, or null when no approved snapshot exists for the receipt.
     */
    public function rateFor(int $organizationId, int $goodsReceivedNoteId, string $currencyCode): ?string;
}
