<?php

namespace App\Modules\Shared\Models\Concerns;

use Illuminate\Database\Eloquent\Concerns\HasUlids;

/**
 * Internal BIGINT primary key for joins + a ULID column ("ulid") used as the
 * public identifier in URLs and API payloads. Sequential IDs are never exposed.
 */
trait HasPublicUlid
{
    use HasUlids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }
}
