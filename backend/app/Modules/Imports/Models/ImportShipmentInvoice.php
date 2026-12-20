<?php

namespace App\Modules\Imports\Models;

use App\Modules\Purchasing\Models\SupplierInvoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Link of a Purchasing supplier invoice to a shipment, with the invoice's own
 * exchange-rate snapshot (never assumed equal to the order's).
 *
 * @property int $id
 * @property int $import_shipment_id
 * @property int $supplier_invoice_id
 * @property string $currency_code
 * @property int|null $exchange_rate_id
 * @property string|null $exchange_rate
 * @property-read SupplierInvoice $invoice
 * @property-read ImportExchangeRate|null $rate
 */
class ImportShipmentInvoice extends Model
{
    protected $table = 'import_shipment_invoices';

    protected $guarded = ['id'];

    /** @return BelongsTo<SupplierInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class, 'supplier_invoice_id');
    }

    /** @return BelongsTo<ImportExchangeRate, $this> */
    public function rate(): BelongsTo
    {
        return $this->belongsTo(ImportExchangeRate::class, 'exchange_rate_id');
    }
}
