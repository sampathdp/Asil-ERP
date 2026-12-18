<?php

namespace App\Modules\Inventory\Http\Resources;

use App\Modules\Inventory\InventoryPermissions;
use App\Modules\Products\Models\Product;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Small, consistent JSON shapes shared by the inventory resources.
 */
final class InventoryJson
{
    /**
     * Costs and values are shown only with inventory.view_costs (decision B15).
     */
    public static function costsVisible(Request $request): bool
    {
        return (bool) $request->user()?->can(InventoryPermissions::VIEW_COSTS);
    }

    /**
     * @return array{id: string, part_number: string, description: string, barcode: string|null, unit_code: string, unit_allows_decimal: bool}
     */
    public static function product(Product $product): array
    {
        return [
            'id' => $product->ulid,
            'part_number' => $product->part_number,
            'description' => $product->description,
            'barcode' => $product->barcode,
            'unit_code' => $product->unit->code,
            'unit_allows_decimal' => $product->unit->allows_decimal,
        ];
    }

    /**
     * @return array{id: string, code: string, name: string}
     */
    public static function warehouse(Warehouse $warehouse): array
    {
        return ['id' => $warehouse->ulid, 'code' => $warehouse->code, 'name' => $warehouse->name];
    }

    /**
     * @return array{id: string, code: string, name: string}|null
     */
    public static function location(?WarehouseLocation $location): ?array
    {
        return $location === null ? null : ['id' => $location->ulid, 'code' => $location->code, 'name' => $location->name];
    }

    /**
     * @return array{id: string, name: string}|null
     */
    public static function user(?Model $user): ?array
    {
        return $user === null ? null : ['id' => (string) $user->getAttribute('ulid'), 'name' => (string) $user->getAttribute('name')];
    }

    /**
     * @return array{amount: string, currency: string}|null
     */
    public static function money(BigDecimal|string|null $amount, string $currency, bool $visible = true): ?array
    {
        if ($amount === null || ! $visible) {
            return null;
        }

        return ['amount' => (string) BigDecimal::of((string) $amount)->toScale(4), 'currency' => $currency];
    }
}
