<?php

namespace App\Modules\Files\Models;

use App\Modules\Files\Enums\FileCategory;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Metadata of a privately stored file. `path` and `disk` are internal and are
 * never serialised to API clients.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property FileCategory $category
 * @property bool $is_sensitive
 * @property string $disk
 * @property string $path
 * @property string $original_name
 * @property string $mime_type
 * @property string $extension
 * @property int $size_bytes
 * @property string $checksum_sha256
 * @property int $uploaded_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class FileRecord extends Model
{
    use HasPublicUlid, SoftDeletes;

    protected $guarded = ['id'];

    protected $hidden = ['disk', 'path'];

    protected function casts(): array
    {
        return [
            'category' => FileCategory::class,
            'is_sensitive' => 'boolean',
            'size_bytes' => 'integer',
        ];
    }
}
