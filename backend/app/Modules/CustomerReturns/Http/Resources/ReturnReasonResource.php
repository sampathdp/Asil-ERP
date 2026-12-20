<?php

namespace App\Modules\CustomerReturns\Http\Resources;

use App\Modules\CustomerReturns\Models\CustomerReturnReason;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin CustomerReturnReason
 */
class ReturnReasonResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return ['id' => $this->ulid, 'code' => $this->code, 'name' => $this->name, 'is_active' => $this->is_active];
    }
}
