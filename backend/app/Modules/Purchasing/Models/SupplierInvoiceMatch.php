<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One finding of the three-way match. Findings are derived data: each run
 * replaces the previous ones.
 *
 * @property int $id
 * @property string $ulid
 * @property int $supplier_invoice_id
 * @property int|null $supplier_invoice_line_id
 * @property string $check_code
 * @property string $message
 * @property string|null $expected
 * @property string|null $actual
 * @property Carbon $created_at
 */
class SupplierInvoiceMatch extends Model
{
    use HasPublicUlid;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];
}
