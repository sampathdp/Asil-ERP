<?php

namespace App\Modules\Suppliers\Models;

use App\Modules\Organization\Models\Organization;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Suppliers\Enums\SupplierStatus;
use App\Modules\Suppliers\Enums\SupplierType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A supplier. Never deleted: history (purchases, payables) must keep pointing
 * at it, so the end of a relationship is "inactive".
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property string $code
 * @property string $name
 * @property SupplierType $supplier_type
 * @property string|null $business_registration_number
 * @property string|null $tax_registration_number
 * @property string|null $contact_person
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $secondary_phone
 * @property string|null $website
 * @property string|null $address_line1
 * @property string|null $address_line2
 * @property string|null $city
 * @property string|null $state_region
 * @property string|null $postal_code
 * @property string $country_code
 * @property string|null $notes
 * @property string|null $internal_description
 * @property SupplierStatus $status
 * @property string|null $status_reason
 * @property Carbon|null $submitted_at
 * @property int|null $submitted_by
 * @property Carbon|null $approved_at
 * @property int|null $approved_by
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Organization $organization
 * @property-read SupplierAccount|null $account
 */
class Supplier extends Model
{
    use HasPublicUlid;

    /**
     * Profile fields only. Code, status and approval stamps are written by
     * dedicated actions.
     */
    protected $fillable = [
        'name', 'supplier_type', 'business_registration_number', 'tax_registration_number', 'contact_person',
        'email', 'phone', 'secondary_phone', 'website', 'address_line1', 'address_line2', 'city', 'state_region',
        'postal_code', 'country_code', 'notes', 'internal_description',
    ];

    protected function casts(): array
    {
        return [
            'supplier_type' => SupplierType::class,
            'status' => SupplierStatus::class,
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    /**
     * Whether purchasing may use this supplier for new documents.
     */
    public function isUsableForPurchasing(): bool
    {
        return $this->status === SupplierStatus::Active;
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return HasMany<SupplierContact, $this>
     */
    public function contacts(): HasMany
    {
        return $this->hasMany(SupplierContact::class);
    }

    /**
     * @return HasOne<SupplierContact, $this>
     */
    public function primaryContact(): HasOne
    {
        return $this->hasOne(SupplierContact::class)->where('is_primary', true)->where('is_active', true);
    }

    /**
     * @return HasMany<SupplierDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(SupplierDocument::class);
    }

    /**
     * @return HasMany<SupplierTerms, $this>
     */
    public function terms(): HasMany
    {
        return $this->hasMany(SupplierTerms::class);
    }

    /**
     * @return HasMany<SupplierBankAccount, $this>
     */
    public function bankAccounts(): HasMany
    {
        return $this->hasMany(SupplierBankAccount::class);
    }

    /**
     * @return HasMany<SupplierStatusHistory, $this>
     */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(SupplierStatusHistory::class);
    }

    /**
     * @return HasOne<SupplierAccount, $this>
     */
    public function account(): HasOne
    {
        return $this->hasOne(SupplierAccount::class);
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
     * @return BelongsTo<Model, $this>
     */
    public function creator(): BelongsTo
    {
        /** @var class-string<Model> $model */
        $model = config('auth.providers.users.model');

        return $this->belongsTo($model, 'created_by');
    }
}
