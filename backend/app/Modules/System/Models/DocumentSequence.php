<?php

namespace App\Modules\System\Models;

use App\Modules\Organization\Models\Organization;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\System\Enums\DocumentType;
use App\Modules\System\Enums\SequenceResetPeriod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property DocumentType $document_type
 * @property string $name
 * @property string $prefix
 * @property string $format
 * @property int $padding
 * @property SequenceResetPeriod $reset_period
 * @property bool $is_active
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Organization $organization
 */
class DocumentSequence extends Model
{
    use HasPublicUlid;

    protected $fillable = ['document_type', 'name', 'prefix', 'format', 'padding', 'reset_period', 'is_active'];

    protected function casts(): array
    {
        return [
            'document_type' => DocumentType::class,
            'reset_period' => SequenceResetPeriod::class,
            'padding' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return HasMany<DocumentSequenceCounter, $this>
     */
    public function counters(): HasMany
    {
        return $this->hasMany(DocumentSequenceCounter::class);
    }
}
