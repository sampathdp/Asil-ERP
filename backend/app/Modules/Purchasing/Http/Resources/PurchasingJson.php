<?php

namespace App\Modules\Purchasing\Http\Resources;

use App\Modules\Purchasing\PurchasingPermissions;
use App\Modules\Purchasing\Support\PurchaseAmounts;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Shared JSON fragments. Prices, discounts and totals are returned only to
 * users with purchasing.view_prices; everyone else gets null.
 */
final class PurchasingJson
{
    public static function pricesVisible(Request $request): bool
    {
        return (bool) $request->user()?->can(PurchasingPermissions::VIEW_PRICES);
    }

    /**
     * @return array{amount: string, currency: string}|null
     */
    public static function money(Request $request, ?string $amount, string $currency): ?array
    {
        if ($amount === null || ! self::pricesVisible($request)) {
            return null;
        }

        return PurchaseAmounts::json($amount, $currency);
    }

    /**
     * @return array{id: string, code: string, name: string}
     */
    public static function supplier(Supplier $supplier): array
    {
        return ['id' => $supplier->ulid, 'code' => $supplier->code, 'name' => $supplier->name];
    }

    /**
     * @return array{id: string, name: string}|null
     */
    public static function user(?Model $user): ?array
    {
        return $user === null ? null : ['id' => (string) $user->getAttribute('ulid'), 'name' => (string) $user->getAttribute('name')];
    }
}
