<?php

namespace App\Modules\Imports\Models;

use App\Modules\Files\Models\FileRecord;
use App\Modules\Imports\Enums\ImportDocumentType;
use App\Modules\Inventory\Models\Concerns\ReferencesUsers;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Link of a private file to a shipment (or one of its costs). Removal is soft
 * and needs a reason; the file itself stays in the Files module.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $import_shipment_id
 * @property int|null $import_shipment_cost_id
 * @property int $file_record_id
 * @property ImportDocumentType $document_type
 * @property string|null $notes
 * @property int|null $attached_by
 * @property Carbon|null $removed_at
 * @property int|null $removed_by
 * @property string|null $removal_reason
 * @property Carbon $created_at
 * @property-read FileRecord $file
 */
class ImportAttachment extends Model
{
    use HasPublicUlid;
    use ReferencesUsers;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['document_type' => ImportDocumentType::class, 'removed_at' => 'datetime'];
    }

    /** @return BelongsTo<FileRecord, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(FileRecord::class, 'file_record_id');
    }

    /** @return BelongsTo<ImportShipmentCost, $this> */
    public function cost(): BelongsTo
    {
        return $this->belongsTo(ImportShipmentCost::class, 'import_shipment_cost_id');
    }

    /** @return BelongsTo<Model, $this> */
    public function attacher(): BelongsTo
    {
        return $this->userRelation('attached_by');
    }
}
