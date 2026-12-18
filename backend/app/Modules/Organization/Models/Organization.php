<?php

namespace App\Modules\Organization\Models;

use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Database\Factories\OrganizationFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property string $code
 * @property string $name
 * @property string|null $legal_name
 * @property string|null $registration_number
 * @property string|null $tax_identification_number
 * @property string $base_currency
 * @property string $timezone
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $address_line1
 * @property string|null $address_line2
 * @property string|null $city
 * @property string $country_code
 * @property bool $is_active
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[UseFactory(OrganizationFactory::class)]
class Organization extends Model
{
    /** @use HasFactory<OrganizationFactory> */
    use HasFactory, HasPublicUlid;

    protected $fillable = [
        'code', 'name', 'legal_name', 'registration_number', 'tax_identification_number',
        'base_currency', 'timezone', 'email', 'phone', 'address_line1', 'address_line2',
        'city', 'country_code', 'is_active',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /**
     * @return HasMany<Branch, $this>
     */
    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    /**
     * @return HasMany<OrganizationSetting, $this>
     */
    public function settings(): HasMany
    {
        return $this->hasMany(OrganizationSetting::class);
    }
}
