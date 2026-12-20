<?php

namespace App\Modules\Shared\Support;

use App\Modules\Shared\Contracts\ReceiptExchangeRates;

/** Default binding: no snapshot, foreign-currency receipts stay refused. */
final class NoReceiptExchangeRates implements ReceiptExchangeRates
{
    public function rateFor(int $organizationId, int $goodsReceivedNoteId, string $currencyCode): ?string
    {
        return null;
    }
}
