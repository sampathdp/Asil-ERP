<?php

namespace App\Modules\Warehouses\Models;

use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Warehouses\Enums\LocationType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $warehouse_id
 * @property int|null $parent_id
 * @property string $code
 * @property string $name
 * @property LocationType $type
 * @property bool $is_active
 * @property bool $is_saleable
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Warehouse $warehouse
 * @property-read WarehouseLocation|null $parent
 */
class WarehouseLocation extends Model
{
    use HasPublicUlid;

    protected $fillable = ['code', 'name', 'type', 'is_active', 'is_saleable'];

    protected function casts(): array
    {
        return ['type' => LocationType::class, 'is_active' => 'boolean', 'is_saleable' => 'boolean'];
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return BelongsTo<WarehouseLocation, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }
}
