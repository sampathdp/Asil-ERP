<?php

namespace App\Modules\Imports\Models;

use App\Modules\Products\Models\Product;
use App\Modules\Purchasing\Models\PurchaseOrderLine;
use App\Modules\Purchasing\Models\SupplierInvoice;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $import_shipment_id
 * @property int $line_no
 * @property int $purchase_order_line_id
 * @property int|null $supplier_invoice_id
 * @property int $product_id
 * @property string $part_number
 * @property string $description
 * @property string|null $supplier_product_reference
 * @property string $unit_code
 * @property string $quantity_ordered
 * @property string $quantity_shipped
 * @property string $currency_code
 * @property string $unit_price
 * @property string $line_value
 * @property string|null $package_info
 * @property string|null $weight_kg
 * @property string|null $volume_cbm
 * @property string|null $notes
 * @property-read ImportShipment $shipment
 * @property-read PurchaseOrderLine $orderLine
 * @property-read Product $product
 * @property-read SupplierInvoice|null $invoice
 */
class ImportShipmentItem extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

    /** @return BelongsTo<ImportShipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(ImportShipment::class, 'import_shipment_id');
    }

    /** @return BelongsTo<PurchaseOrderLine, $this> */
    public function orderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class, 'purchase_order_line_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<SupplierInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class, 'supplier_invoice_id');
    }
}
