<?php

namespace App\Modules\Products\Models;

use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property string $part_number
 * @property string $part_number_normalized
 * @property string $description
 * @property string|null $details
 * @property int|null $category_id
 * @property int $unit_of_measure_id
 * @property string|null $barcode
 * @property bool $is_active
 * @property int|null $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read ProductCategory|null $category
 * @property-read UnitOfMeasure $unit
 */
class Product extends Model
{
    use HasPublicUlid;

    protected $fillable = ['part_number', 'description', 'details', 'barcode'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /**
     * The identity of a part number: upper-case letters and digits only, so
     * spacing and punctuation differences do not create duplicates.
     */
    public static function normalizePartNumber(string $partNumber): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $partNumber) ?? '');
    }

    /**
     * @return BelongsTo<ProductCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'category_id');
    }

    /**
     * @return BelongsTo<UnitOfMeasure, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'unit_of_measure_id');
    }
}
