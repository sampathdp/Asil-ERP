<?php

namespace App\Modules\Inventory\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "Who did it" relations without importing the Identity module's User model.
 */
trait ReferencesUsers
{
    /**
     * @return BelongsTo<Model, $this>
     */
    protected function userRelation(string $column): BelongsTo
    {
        /** @var class-string<Model> $model */
        $model = config('auth.providers.users.model');

        return $this->belongsTo($model, $column);
    }
}
