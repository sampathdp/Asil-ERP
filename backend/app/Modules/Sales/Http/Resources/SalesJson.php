<?php

namespace App\Modules\Sales\Http\Resources;

use Illuminate\Database\Eloquent\Model;

final class SalesJson
{
    /**
     * @return array{id: string, name: string}|null
     */
    public static function user(?Model $user): ?array
    {
        return $user === null ? null : ['id' => (string) $user->getAttribute('ulid'), 'name' => (string) $user->getAttribute('name')];
    }
}
