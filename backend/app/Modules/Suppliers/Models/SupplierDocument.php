<?php

namespace App\Modules\Suppliers\Models;

use App\Modules\Files\Models\FileRecord;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Suppliers\Enums\SupplierDocumentType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A supplier's link to a stored file. Removing it stamps removed_at; the row
 * (who attached it, who removed it, why) stays as upload history.
 *
 * @property int $id
 * @property string $ulid
 * @property int $supplier_id
 * @property int $file_record_id
 * @property SupplierDocumentType $document_type
 * @property string|null $title
 * @property string|null $notes
 * @property Carbon|null $expires_on
 * @property int|null $attached_by
 * @property Carbon|null $removed_at
 * @property int|null $removed_by
 * @property string|null $removal_reason
 * @property Carbon $created_at
 * @property-read Supplier $supplier
 * @property-read FileRecord $file
 * @property-read Model|null $attacher
 */
class SupplierDocument extends Model
{
    use HasPublicUlid;

    protected $fillable = ['document_type', 'title', 'notes', 'expires_on'];

    protected function casts(): array
    {
        return [
            'document_type' => SupplierDocumentType::class,
            'expires_on' => 'date',
            'removed_at' => 'datetime',
        ];
    }

    public function isRemoved(): bool
    {
        return $this->removed_at !== null;
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<FileRecord, $this>
     */
    public function file(): BelongsTo
    {
        return $this->belongsTo(FileRecord::class, 'file_record_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function attacher(): BelongsTo
    {
        /** @var class-string<Model> $model */
        $model = config('auth.providers.users.model');

        return $this->belongsTo($model, 'attached_by');
    }
}
