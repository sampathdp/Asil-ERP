<?php

namespace App\Modules\System\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Installation-wide technical settings (not organization business rules).
 *
 * @property int $id
 * @property string $key
 * @property mixed $value
 * @property string|null $description
 * @property int|null $updated_by
 */
class SystemSetting extends Model
{
    protected $fillable = ['key', 'value', 'description', 'updated_by'];

    protected function casts(): array
    {
        return ['value' => 'json'];
    }

    public static function valueOf(string $key, mixed $default = null): mixed
    {
        $value = static::query()->where('key', $key)->value('value');

        return $value ?? $default;
    }
}
