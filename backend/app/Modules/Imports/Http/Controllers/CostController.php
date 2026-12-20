<?php

namespace App\Modules\Imports\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Imports\Actions\ManageImportCosts;
use App\Modules\Imports\Enums\AllocationMethod;
use App\Modules\Imports\Enums\CapitalizationClass;
use App\Modules\Imports\Enums\CostGroup;
use App\Modules\Imports\Http\Controllers\Concerns\ResolvesImportRecords;
use App\Modules\Imports\Http\Resources\CostCategoryResource;
use App\Modules\Imports\Http\Resources\CostResource;
use App\Modules\Imports\ImportPermissions as P;
use App\Modules\Imports\Models\ImportCostCategory;
use App\Modules\Imports\Models\ImportShipment;
use App\Modules\Imports\Models\ImportShipmentCost;
use App\Modules\Imports\Services\ImportCategories;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class CostController extends Controller
{
    use ResolvesImportRecords;

    private const WITH = ['category', 'vendorSupplier', 'invoice', 'rate', 'calculation', 'creator:id,ulid,name'];

    /**
     * Charges of a shipment (freight, customs, insurance, handling and other), with their rate snapshots and classification.
     */
    public function index(Request $request, ImportShipment $shipment): AnonymousResourceCollection
    {
        Gate::authorize('viewCosts', $shipment);

        return CostResource::collection($shipment->costs()->with(self::WITH)->get());
    }

    public function store(Request $request, ImportShipment $shipment, ManageImportCosts $action): CostResource
    {
        Gate::authorize('manageCosts', $shipment);
        $user = $this->actor($request);
        $data = $request->validate($this->rules());
        $category = $this->categoryOf($user, $data['category_id']);
        $vendor = $this->supplierOf($user, $data['vendor_supplier_id'] ?? null, 'vendor_supplier_id');
        $invoice = $this->invoiceOf($user, $data['supplier_invoice_id'] ?? null);

        $cost = $action->create($user, $shipment, $category, $vendor, $invoice, $data);

        return CostResource::make($cost->load(self::WITH))->withMessage('Charge recorded.');
    }

    public function show(Request $request, ImportShipment $shipment, ImportShipmentCost $cost): CostResource
    {
        Gate::authorize('viewCosts', $shipment);

        return CostResource::make($cost->load(self::WITH));
    }

    public function update(Request $request, ImportShipment $shipment, ImportShipmentCost $cost, ManageImportCosts $action): CostResource
    {
        Gate::authorize('manageCosts', $shipment);
        $user = $this->actor($request);
        $data = $request->validate($this->rules());
        $category = $this->categoryOf($user, $data['category_id']);
        $vendor = $this->supplierOf($user, $data['vendor_supplier_id'] ?? null, 'vendor_supplier_id');
        $invoice = $this->invoiceOf($user, $data['supplier_invoice_id'] ?? null);

        return CostResource::make($action->update($user, $cost, $category, $vendor, $invoice, $data)->load(self::WITH))->withMessage('Charge updated.');
    }

    public function cancel(ReasonRequest $request, ImportShipment $shipment, ImportShipmentCost $cost, ManageImportCosts $action): CostResource
    {
        Gate::authorize('manageCosts', $shipment);

        return CostResource::make($action->cancel($this->actor($request), $cost, $request->reason())->load(self::WITH))->withMessage('Charge cancelled.');
    }

    /**
     * Confirm (or change, with a note) whether the charge enters inventory cost.
     */
    public function review(Request $request, ImportShipment $shipment, ImportShipmentCost $cost, ManageImportCosts $action): CostResource
    {
        Gate::authorize('reviewCosts', $shipment);
        $data = $request->validate([
            'capitalization_class' => ['nullable', Rule::enum(CapitalizationClass::class)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $class = isset($data['capitalization_class']) ? CapitalizationClass::from($data['capitalization_class']) : null;

        return CostResource::make($action->reviewClassification($this->actor($request), $cost, $class, $data['note'] ?? null)->load(self::WITH))->withMessage('Classification reviewed.');
    }

    // --- categories ------------------------------------------------------------------------------

    /**
     * Configurable cost categories. Created with a starting set on first use.
     */
    public function categories(Request $request, ImportCategories $defaults): AnonymousResourceCollection
    {
        abort_unless($request->user()?->can(P::COSTS_VIEW) || $request->user()?->can(P::COSTS_MANAGE_CATEGORIES), 403);
        $user = $this->actor($request);
        $defaults->ensureDefaults($user->organizationId());

        return CostCategoryResource::collection(ImportCostCategory::query()->where('organization_id', $user->organizationId())->orderBy('name')->get());
    }

    public function storeCategory(Request $request, ManageImportCosts $action): CostCategoryResource
    {
        abort_unless($request->user()?->can(P::COSTS_MANAGE_CATEGORIES), 403);
        $data = $request->validate($this->categoryRules());

        return CostCategoryResource::make($action->saveCategory($this->actor($request), null, $data))->withMessage('Category created.');
    }

    public function updateCategory(Request $request, ImportCostCategory $category, ManageImportCosts $action): CostCategoryResource
    {
        abort_unless($request->user()?->can(P::COSTS_MANAGE_CATEGORIES), 403);
        abort_unless($category->organization_id === $this->actor($request)->organizationId(), 404);
        $data = $request->validate($this->categoryRules());

        return CostCategoryResource::make($action->saveCategory($this->actor($request), $category, $data))->withMessage('Category updated.');
    }

    /**
     * @return array<string, mixed>
     */
    private function categoryRules(): array
    {
        return [
            'code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'name' => ['required', 'string', 'max:120'],
            'cost_group' => ['required', Rule::enum(CostGroup::class)],
            'capitalization_class' => ['required', Rule::enum(CapitalizationClass::class)],
            'default_allocation_method' => ['required', Rule::enum(AllocationMethod::class)],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        return [
            'category_id' => ['required', 'string', 'size:26'],
            'description' => ['required', 'string', 'max:255'],
            'vendor_name' => ['nullable', 'string', 'max:150'],
            'vendor_supplier_id' => ['nullable', 'string', 'size:26'],
            'supplier_invoice_id' => ['nullable', 'string', 'size:26'],
            'invoice_reference' => ['nullable', 'string', 'max:100'],
            'reference_document' => ['nullable', 'string', 'max:150'],
            'cost_date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'string', 'regex:'.Amounts::REGEX],
            'currency_code' => ['required', 'string', 'size:3'],
            'exchange_rate_id' => ['nullable', 'string', 'size:26'],
            'capitalization_class' => ['nullable', Rule::enum(CapitalizationClass::class)],
            'allocation_method' => ['nullable', Rule::enum(AllocationMethod::class)],
            'manual_allocations' => ['nullable', 'array'],
            'is_estimate' => ['nullable', 'boolean'],
            'assessment_reference' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
