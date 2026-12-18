<?php

namespace App\Modules\SalesRepresentatives\Models;

use App\Modules\Files\Models\FileRecord;
use App\Modules\Organization\Models\Organization;
use App\Modules\Shared\Domain\Approval\ApprovalStatus;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property string $code
 * @property int|null $user_id
 * @property string $name
 * @property string $nic_number
 * @property string $phone
 * @property string|null $email
 * @property string $address_line1
 * @property string|null $address_line2
 * @property string|null $city
 * @property string|null $district
 * @property int|null $nic_document_file_id
 * @property ApprovalStatus $status
 * @property string|null $status_reason
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property int|null $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Organization $organization
 * @property-read Model|null $user
 * @property-read FileRecord|null $nicDocument
 * @property-read Model|null $approver
 */
class SalesRepresentative extends Model
{
    use HasPublicUlid;

    /**
     * Profile fields only. Code, status, approval and organisation columns are
     * set explicitly by actions.
     */
    protected $fillable = [
        'user_id', 'name', 'nic_number', 'phone', 'email', 'address_line1', 'address_line2',
        'city', 'district', 'nic_document_file_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => ApprovalStatus::class,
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
     * Linked login account (Identity's user model, resolved from config so this
     * module does not import it).
     *
     * @return BelongsTo<Model, $this>
     */
    public function user(): BelongsTo
    {
        /** @var class-string<Model> $model */
        $model = config('auth.providers.users.model');

        return $this->belongsTo($model, 'user_id');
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
     * @return BelongsTo<FileRecord, $this>
     */
    public function nicDocument(): BelongsTo
    {
        return $this->belongsTo(FileRecord::class, 'nic_document_file_id');
    }
}
