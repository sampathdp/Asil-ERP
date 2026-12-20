<?php

namespace App\Modules\Suppliers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Http\Resources\RecordHistoryResource;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Organization\Models\Organization;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Suppliers\Actions\ChangeSupplierStatus;
use App\Modules\Suppliers\Actions\SaveSupplier;
use App\Modules\Suppliers\Data\SupplierData;
use App\Modules\Suppliers\Data\SupplierTermsData;
use App\Modules\Suppliers\Http\Controllers\Concerns\PreparesSuppliers;
use App\Modules\Suppliers\Http\Requests\SaveSupplierRequest;
use App\Modules\Suppliers\Http\Requests\SupplierReasonRequest;
use App\Modules\Suppliers\Http\Resources\SupplierReportRowResource;
use App\Modules\Suppliers\Http\Resources\SupplierResource;
use App\Modules\Suppliers\Http\Resources\SupplierStatusHistoryResource;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Services\SupplierListing;
use App\Modules\Suppliers\Services\SupplierReports;
use App\Modules\Suppliers\SupplierPermissions as P;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class SupplierController extends Controller
{
    use PreparesSuppliers;

    /**
     * List suppliers.
     *
     * Search: code, name, registration number, contact person, email, phone.
     * Filters: code (prefix), name, supplier_type, country_code, city, status, is_active (true = active,
     * false = inactive), registration_number, locality (local|foreign: same country as the company or not),
     * created_from / created_to / updated_from / updated_to (YYYY-MM-DD) and, with suppliers.view_terms,
     * currency, payment_terms, credit (true|false). Sort: name, code, supplier_type, country_code,
     * status, created_at, updated_at.
     */
    public function index(Request $request, SupplierListing $listing): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Supplier::class);

        /** @var OrganizationMember $user */
        $user = $request->user();
        $organization = Organization::query()->findOrFail($user->organizationId());

        $page = $listing->for($request, $user, $organization)->paginate();
        $this->prepare((new Supplier)->newCollection($page->items()), $user);

        return SupplierResource::collection($page);
    }

    /**
     * Dashboard counts (no commercial or financial figures) and the latest registrations.
     */
    public function summary(Request $request, SupplierReports $reports): SupplierReportRowResource
    {
        Gate::authorize('viewAny', Supplier::class);

        /** @var OrganizationMember $user */
        $user = $request->user();
        $organization = Organization::query()->findOrFail($user->organizationId());
        $all = Supplier::query()->where('suppliers.organization_id', $organization->id);

        $recent = (clone $all)->orderByDesc('suppliers.created_at')->orderByDesc('suppliers.id')->limit(5)->get();
        $this->prepare($recent, $user);

        return SupplierReportRowResource::make([
            ...$reports->summary($all, $organization, withCredit: false),
            'recent' => SupplierResource::collection($recent)->resolve($request),
        ]);
    }

    /**
     * Register a supplier. It starts as a draft; submit it for approval when complete.
     */
    public function store(SaveSupplierRequest $request, SaveSupplier $action): SupplierResource
    {
        Gate::authorize('create', Supplier::class);

        /** @var OrganizationMember $user */
        $user = $request->user();
        $validated = $request->validated();

        $supplier = $action->create(
            $user,
            SupplierData::fromValidated($validated),
            isset($validated['terms']) && $validated['terms'] !== [] ? SupplierTermsData::fromValidated($validated['terms']) : null,
            isset($validated['bank_account']) && $validated['bank_account'] !== [] ? $validated['bank_account'] : null,
            $validated['documents'] ?? [],
        );

        return SupplierResource::make($this->prepareOne($supplier, $user))->withMessage('Supplier saved as a draft.');
    }

    /**
     * Show a supplier. Contacts, terms and account blocks appear only with their own permission.
     */
    public function show(Request $request, Supplier $supplier): SupplierResource
    {
        Gate::authorize('view', $supplier);

        /** @var OrganizationMember $user */
        $user = $request->user();

        return SupplierResource::make($this->prepareOne($supplier, $user));
    }

    /**
     * Update the profile. Draft and rejected suppliers need suppliers.update, approved ones
     * suppliers.update_approved; a supplier under review cannot be edited.
     */
    public function update(SaveSupplierRequest $request, Supplier $supplier, SaveSupplier $action): SupplierResource
    {
        Gate::authorize('update', $supplier);

        /** @var OrganizationMember $user */
        $user = $request->user();
        $supplier = $action->update($user, $supplier, SupplierData::fromValidated($request->validated()));

        return SupplierResource::make($this->prepareOne($supplier, $user))->withMessage('Supplier updated.');
    }

    /**
     * Submit a draft for approval (needs an address, a way to reach the supplier and commercial terms).
     */
    public function submit(Request $request, Supplier $supplier, ChangeSupplierStatus $action): SupplierResource
    {
        Gate::authorize('submit', $supplier);

        /** @var OrganizationMember $user */
        $user = $request->user();

        return SupplierResource::make($this->prepareOne($action->submit($user, $supplier), $user))->withMessage('Supplier submitted for approval.');
    }

    /**
     * Send a rejected supplier back for approval.
     */
    public function resubmit(Request $request, Supplier $supplier, ChangeSupplierStatus $action): SupplierResource
    {
        Gate::authorize('submit', $supplier);

        /** @var OrganizationMember $user */
        $user = $request->user();

        return SupplierResource::make($this->prepareOne($action->resubmit($user, $supplier), $user))->withMessage('Supplier resubmitted for approval.');
    }

    /**
     * Approve a supplier that is pending approval. Creates its payables account.
     */
    public function approve(Request $request, Supplier $supplier, ChangeSupplierStatus $action): SupplierResource
    {
        Gate::authorize('approve', $supplier);

        /** @var OrganizationMember $user */
        $user = $request->user();

        return SupplierResource::make($this->prepareOne($action->approve($user, $supplier), $user))->withMessage('Supplier approved.');
    }

    /**
     * Reject a supplier that is pending approval (reason required).
     */
    public function reject(SupplierReasonRequest $request, Supplier $supplier, ChangeSupplierStatus $action): SupplierResource
    {
        Gate::authorize('reject', $supplier);

        /** @var OrganizationMember $user */
        $user = $request->user();

        return SupplierResource::make($this->prepareOne($action->reject($user, $supplier, $request->reason()), $user))->withMessage('Supplier rejected.');
    }

    /**
     * Activate an approved or inactive supplier so purchasing can use it.
     */
    public function activate(Request $request, Supplier $supplier, ChangeSupplierStatus $action): SupplierResource
    {
        Gate::authorize('changeStatus', $supplier);

        /** @var OrganizationMember $user */
        $user = $request->user();

        return SupplierResource::make($this->prepareOne($action->activate($user, $supplier), $user))->withMessage('Supplier activated.');
    }

    /**
     * Deactivate an active supplier (reason required). Existing documents and balances are untouched.
     */
    public function deactivate(SupplierReasonRequest $request, Supplier $supplier, ChangeSupplierStatus $action): SupplierResource
    {
        Gate::authorize('changeStatus', $supplier);

        /** @var OrganizationMember $user */
        $user = $request->user();

        return SupplierResource::make($this->prepareOne($action->deactivate($user, $supplier, $request->reason()), $user))->withMessage('Supplier deactivated.');
    }

    /**
     * Approval history: every lifecycle action with who did it, when and why (newest first).
     */
    public function approvalHistory(Request $request, Supplier $supplier): AnonymousResourceCollection
    {
        Gate::authorize('view', $supplier);

        $history = ListQuery::for($supplier->statusHistory()->getQuery()->with('performer:id,ulid,name'), $request)
            ->sorts(['created_at' => 'created_at'], ['-created_at'])
            ->paginate();

        return SupplierStatusHistoryResource::collection($history);
    }

    /**
     * Change history of the supplier and everything under it (newest first). Events about terms,
     * bank details, documents, contacts and accounts are shown only to users who may view those.
     */
    public function history(Request $request, Supplier $supplier): AnonymousResourceCollection
    {
        Gate::authorize('view', $supplier);

        /** @var OrganizationMember $user */
        $user = $request->user();

        $hidden = [];
        foreach ([
            'supplier_terms.' => P::VIEW_TERMS,
            'supplier_bank_account.' => P::VIEW_BANK_DETAILS,
            'supplier_document.' => P::VIEW_DOCUMENTS,
            'supplier_contact.' => P::VIEW_CONTACTS,
            'supplier_account.' => P::VIEW_ACCOUNTS,
            'supplier_ledger.' => P::VIEW_TRANSACTIONS,
        ] as $prefix => $permission) {
            if (! $user->can($permission)) {
                $hidden[] = $prefix;
            }
        }

        $query = AuditLog::query()
            ->with('actor:id,ulid,name')
            ->where('auditable_type', $supplier->getMorphClass())
            ->where('auditable_id', $supplier->getKey());
        foreach ($hidden as $prefix) {
            $query->where('event', 'not like', $prefix.'%');
        }

        $page = ListQuery::for($query, $request)
            ->filters(['event' => 'event'])
            ->sorts(['created_at' => 'created_at'], ['-created_at'])
            ->paginate();

        return RecordHistoryResource::collection($page);
    }
}
