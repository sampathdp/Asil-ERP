<?php

namespace App\Modules\CustomerReturns\Models;

use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property string $code
 * @property string $name
 * @property bool $is_active
 */
class CustomerReturnReason extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
