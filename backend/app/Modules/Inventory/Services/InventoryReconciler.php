<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Enums\MovementType;
use Illuminate\Support\Facades\DB;

/**
 * Read-only consistency check of the maintained tables against the ledger:
 *
 *  1. every stock balance = sum of its movements (in - out);
 *  2. every cost pool = sum of its pool-affecting movements (quantity and value);
 *  3. every pool quantity = stock on hand in all warehouses + in transit.
 *
 * Reports differences; never "fixes" them (a difference is a defect to be
 * investigated, not something to paper over).
 */
final class InventoryReconciler
{
    /**
     * @return list<array{check: string, product_id: int, warehouse_id: int|null, location_id: int|null, expected: string, actual: string}>
     */
    public function check(int $organizationId): array
    {
        return [
            ...$this->balances($organizationId),
            ...$this->pools($organizationId),
            ...$this->poolCoverage($organizationId),
        ];
    }

    /**
     * @return list<array{check: string, product_id: int, warehouse_id: int|null, location_id: int|null, expected: string, actual: string}>
     */
    private function balances(int $organizationId): array
    {
        $loss = MovementType::TransferLoss->value;
        $valueOnly = [MovementType::LandedCostIn->value, MovementType::LandedCostOut->value];
        $rows = DB::select('
            SELECT COALESCE(b.product_id, m.product_id) AS product_id,
                   COALESCE(b.warehouse_id, m.warehouse_id) AS warehouse_id,
                   COALESCE(b.location_key, m.location_key) AS location_key,
                   COALESCE(m.net, 0) AS expected, COALESCE(b.quantity_on_hand, 0) AS actual
            FROM (
                SELECT warehouse_id, IFNULL(warehouse_location_id, 0) AS location_key, product_id,
                       SUM(quantity_in - quantity_out) AS net
                FROM stock_movements
                WHERE organization_id = ? AND movement_type NOT IN (?, ?, ?)
                GROUP BY warehouse_id, IFNULL(warehouse_location_id, 0), product_id
            ) m
            LEFT JOIN stock_balances b
              ON b.warehouse_id = m.warehouse_id AND b.location_key = m.location_key AND b.product_id = m.product_id
            WHERE b.id IS NULL OR b.quantity_on_hand <> m.net
            UNION ALL
            SELECT b.product_id, b.warehouse_id, b.location_key, 0, b.quantity_on_hand
            FROM stock_balances b
            WHERE b.organization_id = ? AND b.quantity_on_hand <> 0 AND NOT EXISTS (
                SELECT 1 FROM stock_movements sm
                WHERE sm.warehouse_id = b.warehouse_id AND IFNULL(sm.warehouse_location_id, 0) = b.location_key
                  AND sm.product_id = b.product_id AND sm.movement_type NOT IN (?, ?, ?)
            )
        ', [$organizationId, $loss, ...$valueOnly, $organizationId, $loss, ...$valueOnly]);

        return array_map(fn (object $row) => [
            'check' => 'balance_vs_ledger',
            'product_id' => (int) $row->product_id,
            'warehouse_id' => (int) $row->warehouse_id,
            'location_id' => (int) $row->location_key === 0 ? null : (int) $row->location_key,
            'expected' => (string) $row->expected,
            'actual' => (string) $row->actual,
        ], $rows);
    }

    /**
     * @return list<array{check: string, product_id: int, warehouse_id: int|null, location_id: int|null, expected: string, actual: string}>
     */
    private function pools(int $organizationId): array
    {
        $rows = DB::select('
            SELECT p.product_id,
                   COALESCE(m.qty, 0) AS expected_qty, p.quantity AS actual_qty,
                   COALESCE(m.val, 0) AS expected_value, p.total_value AS actual_value
            FROM product_cost_pools p
            LEFT JOIN (
                SELECT product_id,
                       SUM(quantity_in - quantity_out) AS qty,
                       SUM(CASE WHEN quantity_in > 0 OR movement_type = ? THEN total_value ELSE -total_value END) AS val
                FROM stock_movements
                WHERE organization_id = ? AND movement_type NOT IN (?, ?)
                GROUP BY product_id
            ) m ON m.product_id = p.product_id
            WHERE p.organization_id = ?
              AND (p.quantity <> COALESCE(m.qty, 0) OR p.total_value <> COALESCE(m.val, 0))
        ', [MovementType::LandedCostIn->value, $organizationId, MovementType::TransferOut->value, MovementType::TransferIn->value, $organizationId]);

        $issues = [];
        foreach ($rows as $row) {
            $issues[] = [
                'check' => 'pool_vs_ledger',
                'product_id' => (int) $row->product_id,
                'warehouse_id' => null,
                'location_id' => null,
                'expected' => "{$row->expected_qty} / {$row->expected_value}",
                'actual' => "{$row->actual_qty} / {$row->actual_value}",
            ];
        }

        return $issues;
    }

    /**
     * @return list<array{check: string, product_id: int, warehouse_id: int|null, location_id: int|null, expected: string, actual: string}>
     */
    private function poolCoverage(int $organizationId): array
    {
        $rows = DB::select('
            SELECT p.product_id, p.quantity AS actual,
                   COALESCE(b.on_hand, 0) + COALESCE(t.in_transit, 0) AS expected
            FROM product_cost_pools p
            LEFT JOIN (
                SELECT product_id, SUM(quantity_on_hand) AS on_hand
                FROM stock_balances WHERE organization_id = ? GROUP BY product_id
            ) b ON b.product_id = p.product_id
            LEFT JOIN (
                SELECT l.product_id, SUM(l.dispatched_quantity - l.received_quantity - l.lost_quantity) AS in_transit
                FROM stock_transfer_lines l
                JOIN stock_transfers st ON st.id = l.stock_transfer_id
                WHERE st.organization_id = ?
                GROUP BY l.product_id
            ) t ON t.product_id = p.product_id
            WHERE p.organization_id = ?
              AND p.quantity <> COALESCE(b.on_hand, 0) + COALESCE(t.in_transit, 0)
        ', [$organizationId, $organizationId, $organizationId]);

        return array_map(fn (object $row) => [
            'check' => 'pool_vs_on_hand_and_in_transit',
            'product_id' => (int) $row->product_id,
            'warehouse_id' => null,
            'location_id' => null,
            'expected' => (string) $row->expected,
            'actual' => (string) $row->actual,
        ], $rows);
    }
}
