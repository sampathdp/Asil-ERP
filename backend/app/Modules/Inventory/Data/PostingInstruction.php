<?php

namespace App\Modules\Inventory\Data;

use App\Modules\Inventory\Enums\PostingType;
use Illuminate\Database\Eloquent\Model;

final class PostingInstruction
{
    /**
     * @param  list<MovementInstruction>  $movements
     */
    public function __construct(
        public readonly int $organizationId,
        public readonly int $warehouseId,
        public readonly PostingType $type,
        public readonly Model $source,
        public readonly string $referenceNumber,
        public readonly string $transactionDate,
        public readonly int $postedBy,
        public readonly array $movements,
        public readonly ?int $reversesPostingId = null,
        public readonly ?string $notes = null,
    ) {}
}
