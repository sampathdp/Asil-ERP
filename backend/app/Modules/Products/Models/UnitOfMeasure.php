<?php

namespace App\Modules\Products\Models;

use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property string $code
 * @property string $name
 * @property bool $allows_decimal
 * @property bool $is_active
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class UnitOfMeasure extends Model
{
    use HasPublicUlid;

    protected $table = 'units_of_measure';

    protected $fillable = ['code', 'name', 'allows_decimal', 'is_active'];

    protected function casts(): array
    {
        return ['allows_decimal' => 'boolean', 'is_active' => 'boolean'];
    }
}
