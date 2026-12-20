<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $ulid
 * @property int $supplier_credit_note_id
 * @property int $line_no
 * @property int|null $supplier_invoice_line_id
 * @property string $description
 * @property string $quantity
 * @property string $unit_price
 * @property string $tax_rate
 * @property string $subtotal
 * @property string $tax_amount
 * @property string $total
 */
class SupplierCreditNoteLine extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];
}
