<?php

namespace App\Modules\Inventory\Http\Resources;

use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * Pre-posting review of an opening stock batch.
 *
 * @property array{can_post: bool, line_count: int, total_value: string, currency: string, issues: list<array{line_id: string|null, code: string, message: string}>} $resource
 */
class OpeningStockReviewResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** True when the batch is submitted and has no issues. */
            'can_post' => (bool) $this->resource['can_post'],
            'line_count' => (int) $this->resource['line_count'],
            /** @var array{amount: string, currency: string}|null Sum of quantity x unit cost; null without inventory.view_costs. */
            'total_value' => InventoryJson::money($this->resource['total_value'], $this->resource['currency'], InventoryJson::costsVisible($request)),
            /** @var list<array{line_id: string|null, code: string, message: string}> */
            'issues' => $this->resource['issues'],
        ];
    }
}
