<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerCreditPolicy;
use App\Modules\Inventory\Http\Controllers\ResolvesInventoryRecords;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Services\ReservationService;
use App\Modules\Pricing\Services\PriceResolver;
use App\Modules\Products\Models\Product;
use App\Modules\Sales\Enums\PaymentTerms;
use App\Modules\Sales\Enums\SalesChannel;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\SalesPermissions as P;
use App\Modules\Sales\Services\SalesScope;
use App\Modules\Shared\Contracts\CustomerReceivables;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Domain\Approval\ApprovalStatus;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\ListQuery;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * What a sales user needs while building an order: their customers, the price
 * that would apply, and stock availability by warehouse.
 */
class SalesLookupController extends Controller
{
    use ResolvesInventoryRecords;

    /**
     * Customers the user may serve (assigned to their representative record, or all with sales_orders.view_all).
     *
     * Search: code, shop name, owner name, phone. Credit figures need sales_orders.view_credit;
     * outstanding is null while no receivables data exists (Stage 2.8).
     */
    public function customers(Request $request, CustomerCreditPolicy $credit, CustomerReceivables $receivables): JsonResponse
    {
        Gate::authorize('viewAny', SalesOrder::class);
        $user = $this->user($request);
        $showCredit = $user->can(P::ORDERS_VIEW_CREDIT);

        $page = ListQuery::for(
            SalesScope::customers($user, Customer::query())->where('status', ApprovalStatus::Active)->with('salesRepresentative'),
            $request,
        )
            ->searchable(['code', 'shop_name', 'owner_name', 'phone'])
            ->filters([])
            ->sorts(['shop_name' => 'shop_name', 'code' => 'code'], ['shop_name'])
            ->paginate();

        $rows = collect($page->items())->map(function (Customer $c) use ($showCredit, $credit, $receivables, $user): array {
            $row = [
                'id' => $c->ulid,
                'code' => $c->code,
                'shop_name' => $c->shop_name,
                'owner_name' => $c->owner_name,
                'phone' => $c->phone,
                'delivery_address' => trim(implode(', ', array_filter([$c->address_line1, $c->address_line2, $c->city]))),
                'status' => $c->status->value,
                'sales_representative' => $c->salesRepresentative === null ? null : ['id' => $c->salesRepresentative->ulid, 'code' => $c->salesRepresentative->code, 'name' => $c->salesRepresentative->name],
            ];
            if ($showCredit) {
                $outstanding = $receivables->outstanding($user->organizationId(), $c->id);
                $row['credit'] = [
                    'credit_limit' => $c->credit_limit->getAmount()->toScale(4)->__toString(),
                    'credit_period_days' => $c->credit_period_days,
                    'currency_code' => $c->currency_code,
                    'outstanding' => $outstanding?->getAmount()->toScale(4)->__toString(),
                    'available' => $outstanding === null ? null : $credit->availableCredit($c, $outstanding)->getAmount()->toScale(4)->__toString(),
                    /** False until Stage 2.8: outstanding, overdue and credit-period rules cannot be enforced. */
                    'receivables_available' => $outstanding !== null,
                ];
            }

            return $row;
        })->all();

        return ApiResponse::message('Customers.', ['customers' => $rows, 'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage()]]);
    }

    /**
     * The price that would apply today, by customer-independent channel and payment terms. Needs sales_orders.view_prices.
     *
     * Query: sales_channel, payment_terms, product_ids[] (public ids).
     */
    public function pricing(Request $request, PriceResolver $prices): JsonResponse
    {
        Gate::authorize('viewAny', SalesOrder::class);
        abort_unless($request->user()?->can(P::ORDERS_VIEW_PRICES), 403);
        $data = $request->validate([
            'sales_channel' => ['required', Rule::enum(SalesChannel::class)],
            'payment_terms' => ['required', Rule::enum(PaymentTerms::class)],
            'product_ids' => ['required', 'array', 'min:1', 'max:100'],
            'product_ids.*' => ['string', 'size:26'],
        ]);
        $user = $this->user($request);
        $type = SalesChannel::from($data['sales_channel'])->priceType(PaymentTerms::from($data['payment_terms']));
        $rows = Product::query()->where('organization_id', $user->organizationId())->whereIn('ulid', $data['product_ids'])->get()->map(function (Product $p) use ($prices, $type): array {
            $price = $prices->current($p, $type);

            return ['product_id' => $p->ulid, 'part_number' => $p->part_number, 'price_type' => $type->value, 'unit_price' => $price?->getAmount()->toScale(4)->__toString(), 'price_set' => $price !== null];
        })->all();

        return ApiResponse::message('Prices.', ['prices' => $rows]);
    }

    /**
     * Stock on hand, reserved and available at one warehouse.
     *
     * Query: warehouse_id (required), search (part number, description, barcode) or product_id.
     */
    public function availability(Request $request, ReservationService $reservations): JsonResponse
    {
        abort_unless($request->user()?->can(P::RESERVATIONS_VIEW), 403);
        $user = $this->user($request);
        $data = $request->validate([
            'warehouse_id' => ['required', 'string', 'size:26'],
            'search' => ['nullable', 'string', 'max:100'],
            'product_id' => ['nullable', 'string', 'size:26'],
        ]);
        $warehouse = $this->warehouseInScope($user, $data['warehouse_id'], 'warehouse_id');
        $products = Product::query()->where('organization_id', $user->organizationId())->where('is_active', true)
            ->when($data['product_id'] ?? null, fn (Builder $q, string $ulid) => $q->where('ulid', $ulid))
            ->when($data['search'] ?? null, fn (Builder $q, string $term) => $this->productSearch($q, $term, 'id'))
            ->with('unit')->orderBy('part_number')->limit(25)->get();

        $onHand = StockBalance::query()->where('warehouse_id', $warehouse->id)->whereIn('product_id', $products->pluck('id'))
            ->groupBy('product_id')->selectRaw('product_id, SUM(quantity_on_hand) qty')->pluck('qty', 'product_id');
        $available = $reservations->available($user->organizationId(), $warehouse->id, $products->pluck('id')->all());

        $rows = $products->map(fn (Product $p): array => [
            'product_id' => $p->ulid,
            'part_number' => $p->part_number,
            'description' => $p->description,
            'unit_code' => $p->unit->code,
            'on_hand' => (string) BigDecimal::of((string) ($onHand[$p->id] ?? '0'))->toScale(4),
            'available' => (string) $available[$p->id],
        ])->all();

        return ApiResponse::message('Availability.', ['warehouse' => ['id' => $warehouse->ulid, 'code' => $warehouse->code], 'products' => $rows]);
    }

    private function user(Request $request): OrganizationMember
    {
        /** @var OrganizationMember $user */
        $user = $request->user();

        return $user;
    }
}
