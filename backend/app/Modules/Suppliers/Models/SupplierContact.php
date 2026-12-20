<?php

namespace App\Modules\Suppliers\Models;

use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $supplier_id
 * @property string $name
 * @property string|null $designation
 * @property string|null $department
 * @property string|null $email
 * @property string|null $mobile
 * @property string|null $office_phone
 * @property string|null $whatsapp_number
 * @property string|null $notes
 * @property bool $is_primary
 * @property bool $is_active
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Supplier $supplier
 */
class SupplierContact extends Model
{
    use HasPublicUlid;

    protected $fillable = [
        'name', 'designation', 'department', 'email', 'mobile', 'office_phone', 'whatsapp_number', 'notes',
    ];

    protected function casts(): array
    {
        return ['is_primary' => 'boolean', 'is_active' => 'boolean'];
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
