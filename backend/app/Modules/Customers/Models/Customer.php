<?php

namespace App\Modules\Customers\Models;

use App\Modules\Files\Models\FileRecord;
use App\Modules\Organization\Models\Organization;
use App\Modules\SalesRepresentatives\Models\SalesRepresentative;
use App\Modules\Shared\Casts\MoneyCast;
use App\Modules\Shared\Domain\Approval\ApprovalStatus;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property string $code
 * @property string $shop_name
 * @property string $owner_name
 * @property string|null $br_number
 * @property int|null $br_document_file_id
 * @property string|null $owner_nic_number
 * @property int|null $owner_nic_file_id
 * @property string $address_line1
 * @property string|null $address_line2
 * @property string|null $city
 * @property string|null $district
 * @property string|null $latitude
 * @property string|null $longitude
 * @property string $phone
 * @property string|null $email
 * @property string|null $whatsapp_number
 * @property int|null $sales_representative_id
 * @property Money $credit_limit
 * @property string $currency_code
 * @property int $credit_period_days
 * @property ApprovalStatus $status
 * @property string|null $status_reason
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property int|null $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Organization $organization
 * @property-read SalesRepresentative|null $salesRepresentative
 * @property-read FileRecord|null $brDocument
 * @property-read FileRecord|null $ownerNicDocument
 * @property-read Model|null $approver
 */
class Customer extends Model
{
    use HasPublicUlid;

    /**
     * Profile fields only. Code, status, representative and credit terms are
     * changed by dedicated actions with their own permissions.
     */
    protected $fillable = [
        'shop_name', 'owner_name', 'br_number', 'owner_nic_number', 'address_line1', 'address_line2',
        'city', 'district', 'latitude', 'longitude', 'phone', 'email', 'whatsapp_number',
    ];

    protected function casts(): array
    {
        return [
            'status' => ApprovalStatus::class,
            'credit_limit' => MoneyCast::class.':currency_code',
            'credit_period_days' => 'integer',
            'approved_at' => 'datetime',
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
     * @return BelongsTo<SalesRepresentative, $this>
     */
    public function salesRepresentative(): BelongsTo
    {
        return $this->belongsTo(SalesRepresentative::class);
    }

    /**
     * @return BelongsTo<FileRecord, $this>
     */
    public function brDocument(): BelongsTo
    {
        return $this->belongsTo(FileRecord::class, 'br_document_file_id');
    }

    /**
     * @return BelongsTo<FileRecord, $this>
     */
    public function ownerNicDocument(): BelongsTo
    {
        return $this->belongsTo(FileRecord::class, 'owner_nic_file_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function approver(): BelongsTo
    {
        /** @var class-string<Model> $model */
        $model = config('auth.providers.users.model');

        return $this->belongsTo($model, 'approved_by');
    }

    /**
     * @return HasMany<CustomerRepresentativeAssignment, $this>
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(CustomerRepresentativeAssignment::class);
    }
}
