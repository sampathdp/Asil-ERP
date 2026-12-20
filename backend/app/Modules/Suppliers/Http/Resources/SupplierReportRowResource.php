<?php

namespace App\Modules\Suppliers\Http\Resources;

use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * A report payload (summary, status, type/country): plain counts, no money.
 *
 * @property-read array<string, mixed> $resource
 */
class SupplierReportRowResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return $this->resource;
    }
}
