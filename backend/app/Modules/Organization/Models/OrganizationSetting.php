<?php

namespace App\Modules\Organization\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $organization_id
 * @property string $key
 * @property mixed $value
 * @property int|null $updated_by
 */
class OrganizationSetting extends Model
{
    protected $fillable = ['organization_id', 'key', 'value', 'updated_by'];

    protected function casts(): array
    {
        return ['value' => 'json'];
    }
}
