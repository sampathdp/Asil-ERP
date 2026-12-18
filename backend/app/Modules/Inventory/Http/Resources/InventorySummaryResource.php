<?php

namespace App\Modules\Inventory\Http\Resources;

use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * Inventory dashboard figures for the user's warehouses.
 *
 * @property array{warehouses: list<array{id: string, code: string, name: string, products_in_stock: int, value: string|null}>, total_value: string|null, currency: string, products_in_stock: int, adjustments_awaiting_approval: int|null, transfers_to_approve: int|null, transfers_to_dispatch: int|null, transfers_to_receive: int|null, recent_postings: list<array{id: string, reference_number: string, posting_type: string, posting_type_label: string, warehouse_code: string, transaction_date: string, posted_at: string}>} $resource
 */
class InventorySummaryResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $costs = InventoryJson::costsVisible($request);
        $currency = $this->resource['currency'];

        return [
            /**
             * Distinct products with stock on hand in the user's warehouses.
             *
             * @var int
             */
            'products_in_stock' => $this->resource['products_in_stock'],
            /** @var array{amount: string, currency: string}|null */
            'total_value' => InventoryJson::money($this->resource['total_value'], $currency, $costs),
            /** @var list<array{id: string, code: string, name: string, products_in_stock: int, value: array{amount: string, currency: string}|null}> */
            'warehouses' => array_map(fn (array $row) => [
                'id' => $row['id'],
                'code' => $row['code'],
                'name' => $row['name'],
                'products_in_stock' => $row['products_in_stock'],
                'value' => InventoryJson::money($row['value'], $currency, $costs),
            ], $this->resource['warehouses']),
            /**
             * Null without stock_adjustments.view.
             *
             * @var int|null
             */
            'adjustments_awaiting_approval' => $this->resource['adjustments_awaiting_approval'],
            /**
             * Null without stock_transfers.view.
             *
             * @var int|null
             */
            'transfers_to_approve' => $this->resource['transfers_to_approve'],
            /** @var int|null */
            'transfers_to_dispatch' => $this->resource['transfers_to_dispatch'],
            /** @var int|null */
            'transfers_to_receive' => $this->resource['transfers_to_receive'],
            /**
             * Latest postings (needs inventory.view_ledger, otherwise empty).
             *
             * @var list<array{id: string, reference_number: string, posting_type: string, posting_type_label: string, warehouse_code: string, transaction_date: string, posted_at: string}>
             */
            'recent_postings' => $this->resource['recent_postings'],
        ];
    }
}
