<?php

namespace App\Modules\Imports\Models;

use App\Modules\Imports\Enums\CalculationStatus;
use App\Modules\Inventory\Models\Concerns\ReferencesUsers;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $import_shipment_id
 * @property string $number
 * @property CalculationStatus $status
 * @property string|null $status_reason
 * @property string $currency_code
 * @property string $purchase_total
 * @property string $capitalized_total
 * @property string $excluded_total
 * @property string $rounding_total
 * @property string $posted_total
 * @property string $unabsorbed_total
 * @property array<string, mixed> $snapshot
 * @property list<array<string, mixed>>|null $warnings
 * @property int|null $created_by
 * @property int|null $submitted_by
 * @property Carbon|null $submitted_at
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property int|null $posted_by
 * @property Carbon|null $posted_at
 * @property int|null $reversed_by
 * @property Carbon|null $reversed_at
 * @property Carbon $created_at
 * @property-read ImportShipment $shipment
 * @property-read Collection<int, ImportLandedCostLine> $lines
 * @property-read Collection<int, ImportCostAllocation> $allocations
 */
class ImportLandedCostCalculation extends Model
{
    use HasPublicUlid;
    use ReferencesUsers;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => CalculationStatus::class,
            'snapshot' => 'array',
            'warnings' => 'array',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'posted_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ImportShipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(ImportShipment::class, 'import_shipment_id');
    }

    /** @return HasMany<ImportLandedCostLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(ImportLandedCostLine::class)->orderBy('id');
    }

    /** @return HasMany<ImportCostAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(ImportCostAllocation::class)->orderBy('id');
    }

    /** @return HasMany<ImportLandedCostPosting, $this> */
    public function postings(): HasMany
    {
        return $this->hasMany(ImportLandedCostPosting::class)->orderBy('id');
    }

    /** @return BelongsTo<Model, $this> */
    public function creator(): BelongsTo
    {
        return $this->userRelation('created_by');
    }

    /** @return BelongsTo<Model, $this> */
    public function approver(): BelongsTo
    {
        return $this->userRelation('approved_by');
    }
}
