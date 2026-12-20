<?php

namespace App\Modules\Imports\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Http\Resources\RecordHistoryResource;
use App\Modules\Audit\Services\AuditTrail;
use App\Modules\Imports\Actions\ManageShipments;
use App\Modules\Imports\Enums\ShipmentStatus;
use App\Modules\Imports\Enums\ShipmentType;
use App\Modules\Imports\Http\Controllers\Concerns\ResolvesImportRecords;
use App\Modules\Imports\Http\Resources\ShipmentHistoryResource;
use App\Modules\Imports\Http\Resources\ShipmentItemResource;
use App\Modules\Imports\Http\Resources\ShipmentResource;
use App\Modules\Imports\Models\ImportShipment;
use App\Modules\Imports\Models\ImportShipmentItem;
use App\Modules\Imports\Services\ShipmentHistory;
use App\Modules\Imports\Services\ShipmentReceiving;
use App\Modules\Inventory\Services\InventoryScope;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\PurchaseOrderLine;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use App\Modules\Shared\Support\Amounts;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Services\SupplierDirectory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ShipmentController extends Controller
{
    use ResolvesImportRecords;

    private const DETAIL = [
        'supplier', 'warehouse', 'creator:id,ulid,name', 'approver:id,ulid,name',
        'orderLinks.order', 'orderLinks.rate', 'invoiceLinks.invoice', 'invoiceLinks.rate',
        'items.product', 'items.orderLine.order', 'items.invoice',
        'receiptLinks.note.order', 'receiptLinks.note.posting', 'receiptLinks.note.lines.orderLine',
    ];

    /**
     * List import shipments.
     *
     * Search: number, name, tracking reference, bill of lading, airway bill, container number.
     * Filters: status, supplier_id, warehouse_id, shipment_type, eta_from, eta_to, open (1 = not closed or cancelled).
     * Sort: created_at, number, estimated_arrival_date.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', ImportShipment::class);
        $user = $this->actor($request);

        $shipments = ListQuery::for(
            ImportShipment::query()
                ->where('organization_id', $user->organizationId())
                ->whereIn('destination_warehouse_id', InventoryScope::warehouseIds($user))
                ->with(['supplier', 'warehouse'])
                ->withCount('items'),
            $request,
        )
            ->searchable(['number', 'name', 'tracking_reference', 'bill_of_lading_number', 'airway_bill_number', 'container_number'])
            ->filters([
                'status' => function (Builder $query, string $value): void {
                    $this->assertEnum(ShipmentStatus::class, $value, 'filter');
                    $query->where('status', $value);
                },
                'shipment_type' => function (Builder $query, string $value): void {
                    $this->assertEnum(ShipmentType::class, $value, 'filter');
                    $query->where('shipment_type', $value);
                },
                'supplier_id' => fn (Builder $query, string $ulid) => $query->whereIn('supplier_id', Supplier::query()->select('id')->where('ulid', $ulid)),
                'warehouse_id' => $this->warehouseFilter('destination_warehouse_id'),
                'eta_from' => fn (Builder $query, string $value) => $query->where('estimated_arrival_date', '>=', $this->date($value)),
                'eta_to' => fn (Builder $query, string $value) => $query->where('estimated_arrival_date', '<=', $this->date($value)),
                'open' => fn (Builder $query, string $value) => $value === '1' ? $query->whereNotIn('status', [ShipmentStatus::Closed->value, ShipmentStatus::Cancelled->value]) : null,
            ])
            ->sorts(['created_at' => 'created_at', 'number' => 'number', 'estimated_arrival_date' => 'estimated_arrival_date'], ['-created_at'])
            ->paginate();

        return ShipmentResource::collection($shipments);
    }

    /**
     * Register a shipment (draft). It never creates stock.
     */
    public function store(Request $request, ManageShipments $action, SupplierDirectory $suppliers): ShipmentResource
    {
        Gate::authorize('create', ImportShipment::class);
        $user = $this->actor($request);
        $data = $request->validate($this->rules(true));
        $supplier = $suppliers->findUsable($user->organizationId(), (string) $data['supplier_id']);
        $warehouse = $this->warehouseInScope($user, (string) $data['destination_warehouse_id'], 'destination_warehouse_id');

        return $this->detail($action->create($user, $supplier, $warehouse, $data))->withMessage('Import shipment created.');
    }

    public function show(Request $request, ImportShipment $shipment): ShipmentResource
    {
        Gate::authorize('view', $shipment);

        return $this->detail($shipment);
    }

    /**
     * Change a shipment: every header field while draft, tracking details afterwards.
     */
    public function update(Request $request, ImportShipment $shipment, ManageShipments $action): ShipmentResource
    {
        Gate::authorize('update', $shipment);
        $user = $this->actor($request);
        $data = $request->validate($this->rules(false));
        $warehouse = isset($data['destination_warehouse_id']) ? $this->warehouseInScope($user, (string) $data['destination_warehouse_id'], 'destination_warehouse_id') : null;

        return $this->detail($action->update($user, $shipment, $warehouse, $data))->withMessage('Import shipment updated.');
    }

    public function submit(Request $request, ImportShipment $shipment, ManageShipments $action): ShipmentResource
    {
        Gate::authorize('submit', $shipment);

        return $this->detail($action->submit($this->actor($request), $shipment))->withMessage('Shipment submitted for approval.');
    }

    /**
     * Approve (never the creator or the submitter).
     */
    public function approve(Request $request, ImportShipment $shipment, ManageShipments $action): ShipmentResource
    {
        Gate::authorize('approve', $shipment);

        return $this->detail($action->approve($this->actor($request), $shipment))->withMessage('Shipment approved.');
    }

    public function reject(ReasonRequest $request, ImportShipment $shipment, ManageShipments $action): ShipmentResource
    {
        Gate::authorize('approve', $shipment);

        return $this->detail($action->reject($this->actor($request), $shipment, $request->reason()))->withMessage('Shipment returned to draft.');
    }

    /**
     * Move the shipment to a later step (booked, in transit, arrived, customs, received, closed, cancelled).
     * The lifecycle decides what is allowed; received statuses are checked against posted receipts.
     */
    public function transition(Request $request, ImportShipment $shipment, ManageShipments $action): ShipmentResource
    {
        Gate::authorize('manageStatus', $shipment);
        $data = $request->validate([
            'status' => ['required', Rule::enum(ShipmentStatus::class)],
            'reason' => ['nullable', 'string', 'max:500'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return $this->detail($action->transition($this->actor($request), $shipment, $data))->withMessage('Shipment status updated.');
    }

    public function history(Request $request, ImportShipment $shipment, ShipmentHistory $history): AnonymousResourceCollection
    {
        Gate::authorize('view', $shipment);

        return ShipmentHistoryResource::collection($history->for($shipment));
    }

    /**
     * Field-level audit trail of the shipment.
     */
    public function audit(Request $request, ImportShipment $shipment, AuditTrail $trail): AnonymousResourceCollection
    {
        Gate::authorize('view', $shipment);

        return RecordHistoryResource::collection($trail->for($shipment, $request));
    }

    // --- purchase orders and invoices ------------------------------------------------------------

    public function linkOrder(Request $request, ImportShipment $shipment, ManageShipments $action): ShipmentResource
    {
        Gate::authorize('manageItems', $shipment);
        $data = $request->validate(['purchase_order_id' => ['required', 'string', 'size:26'], 'exchange_rate_id' => ['nullable', 'string', 'size:26']]);
        $order = $this->orderOf($this->actor($request), $data['purchase_order_id']);
        $action->linkOrder($this->actor($request), $shipment, $order, $data['exchange_rate_id'] ?? null);

        return $this->detail($shipment)->withMessage('Purchase order linked.');
    }

    public function unlinkOrder(Request $request, ImportShipment $shipment, string $order, ManageShipments $action): ShipmentResource
    {
        Gate::authorize('manageItems', $shipment);
        $action->unlinkOrder($this->actor($request), $shipment, $this->orderOf($this->actor($request), $order, 'purchase_order_id'));

        return $this->detail($shipment)->withMessage('Purchase order unlinked.');
    }

    public function linkInvoice(Request $request, ImportShipment $shipment, ManageShipments $action): ShipmentResource
    {
        Gate::authorize('manageItems', $shipment);
        $data = $request->validate(['supplier_invoice_id' => ['required', 'string', 'size:26'], 'exchange_rate_id' => ['nullable', 'string', 'size:26']]);
        $invoice = $this->invoiceOf($this->actor($request), $data['supplier_invoice_id']);
        $action->linkInvoice($this->actor($request), $shipment, $invoice ?? throw ValidationException::withMessages(['supplier_invoice_id' => 'Required.']), $data['exchange_rate_id'] ?? null);

        return $this->detail($shipment)->withMessage('Invoice linked.');
    }

    public function unlinkInvoice(Request $request, ImportShipment $shipment, string $invoice, ManageShipments $action): ShipmentResource
    {
        Gate::authorize('manageItems', $shipment);
        $model = $this->invoiceOf($this->actor($request), $invoice) ?? throw ValidationException::withMessages(['supplier_invoice_id' => 'Required.']);
        $action->unlinkInvoice($this->actor($request), $shipment, $model);

        return $this->detail($shipment)->withMessage('Invoice unlinked.');
    }

    // --- items -----------------------------------------------------------------------------------

    public function storeItem(Request $request, ImportShipment $shipment, ManageShipments $action): ShipmentItemResource
    {
        Gate::authorize('manageItems', $shipment);
        $user = $this->actor($request);
        $data = $request->validate(['purchase_order_line_id' => ['required', 'string', 'size:26'], ...$this->itemRules()]);
        $line = PurchaseOrderLine::query()->where('ulid', $data['purchase_order_line_id'])
            ->whereIn('purchase_order_id', PurchaseOrder::query()->select('id')->where('organization_id', $user->organizationId()))->first()
            ?? throw ValidationException::withMessages(['purchase_order_line_id' => 'The selected order line does not exist.']);
        $invoice = $this->invoiceOf($user, $data['supplier_invoice_id'] ?? null);

        $item = $action->saveItem($user, $shipment, null, $line, $invoice, $data);
        $item->load(['product', 'orderLine.order', 'invoice']);

        return ShipmentItemResource::make($item)->withMessage('Item added.');
    }

    public function updateItem(Request $request, ImportShipment $shipment, ImportShipmentItem $item, ManageShipments $action): ShipmentItemResource
    {
        Gate::authorize('manageItems', $shipment);
        $user = $this->actor($request);
        $data = $request->validate($this->itemRules());
        $invoice = $this->invoiceOf($user, $data['supplier_invoice_id'] ?? null);

        $item = $action->saveItem($user, $shipment, $item, null, $invoice, $data);
        $item->load(['product', 'orderLine.order', 'invoice']);

        return ShipmentItemResource::make($item)->withMessage('Item updated.');
    }

    public function destroyItem(Request $request, ImportShipment $shipment, ImportShipmentItem $item, ManageShipments $action): JsonResponse
    {
        Gate::authorize('manageItems', $shipment);
        $action->removeItem($this->actor($request), $shipment, $item);

        return ApiResponse::message('Item removed.');
    }

    // --- receipts --------------------------------------------------------------------------------

    public function linkReceipt(Request $request, ImportShipment $shipment, ManageShipments $action): ShipmentResource
    {
        Gate::authorize('manageItems', $shipment);
        $data = $request->validate(['goods_received_note_id' => ['required', 'string', 'size:26']]);
        $action->linkReceipt($this->actor($request), $shipment, $this->receiptOf($this->actor($request), $data['goods_received_note_id']));

        return $this->detail($shipment)->withMessage('Goods receipt linked.');
    }

    public function unlinkReceipt(Request $request, ImportShipment $shipment, string $receipt, ManageShipments $action): ShipmentResource
    {
        Gate::authorize('manageItems', $shipment);
        $action->unlinkReceipt($this->actor($request), $shipment, $this->receiptOf($this->actor($request), $receipt));

        return $this->detail($shipment)->withMessage('Goods receipt unlinked.');
    }

    // --- helpers ---------------------------------------------------------------------------------

    private function detail(ImportShipment $shipment): ShipmentResource
    {
        $created = $shipment->wasRecentlyCreated;
        $shipment = $shipment->fresh() ?? $shipment;
        $shipment->wasRecentlyCreated = $created;
        $shipment->load(self::DETAIL);
        $shipment->setAttribute('receiving', app(ShipmentReceiving::class)->quantities($shipment));

        return ShipmentResource::make($shipment);
    }

    /**
     * @return array<string, mixed>
     */
    private function itemRules(): array
    {
        return [
            'quantity_shipped' => ['required', 'string', 'regex:'.Amounts::REGEX],
            'supplier_invoice_id' => ['nullable', 'string', 'size:26'],
            'supplier_product_reference' => ['nullable', 'string', 'max:100'],
            'package_info' => ['nullable', 'string', 'max:150'],
            'weight_kg' => ['nullable', 'string', 'regex:'.Amounts::REGEX],
            'volume_cbm' => ['nullable', 'string', 'regex:'.Amounts::REGEX],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:200'],
            'supplier_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            'destination_warehouse_id' => [$required, 'string', 'size:26'],
            'shipment_type' => [$required, Rule::enum(ShipmentType::class)],
            'shipping_method' => ['nullable', 'string', 'max:100'],
            'origin_country' => ['nullable', 'string', 'size:2'],
            'origin_port' => ['nullable', 'string', 'max:100'],
            'destination_country' => ['nullable', 'string', 'size:2'],
            'destination_port' => ['nullable', 'string', 'max:100'],
            'booking_date' => ['nullable', 'date_format:Y-m-d'],
            'dispatch_date' => ['nullable', 'date_format:Y-m-d'],
            'estimated_arrival_date' => ['nullable', 'date_format:Y-m-d'],
            'freight_forwarder' => ['nullable', 'string', 'max:150'],
            'shipping_agent' => ['nullable', 'string', 'max:150'],
            'tracking_reference' => ['nullable', 'string', 'max:100'],
            'bill_of_lading_number' => ['nullable', 'string', 'max:100'],
            'airway_bill_number' => ['nullable', 'string', 'max:100'],
            'container_number' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'internal_remarks' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
