<?php

namespace App\Modules\Suppliers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Organization\Models\Organization;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Suppliers\Http\Controllers\Concerns\PreparesSuppliers;
use App\Modules\Suppliers\Http\Resources\SupplierReportRowResource;
use App\Modules\Suppliers\Http\Resources\SupplierResource;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Services\SupplierListing;
use App\Modules\Suppliers\Services\SupplierReports;
use App\Modules\Suppliers\SupplierPermissions as P;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Supplier reports. All of them accept the same search and filters as the
 * supplier list (SupplierListing), so totals and rows agree. They contain
 * counts only; no monetary totals exist at this stage.
 */
class SupplierReportController extends Controller
{
    use PreparesSuppliers;

    /**
     * Totals: suppliers by status, local/foreign, type and (with suppliers.view_terms) credit suppliers; plus the country breakdown.
     */
    public function summary(Request $request, SupplierListing $listing, SupplierReports $reports): SupplierReportRowResource
    {
        [$user, $organization, $constrained] = $this->scope($request, $listing);

        return SupplierReportRowResource::make([
            ...$reports->summary($constrained, $organization, withCredit: $user->can(P::VIEW_TERMS)),
            'by_country' => $reports->byCountry($constrained),
        ]);
    }

    /**
     * Suppliers per lifecycle status.
     */
    public function status(Request $request, SupplierListing $listing, SupplierReports $reports): SupplierReportRowResource
    {
        [, , $constrained] = $this->scope($request, $listing);
        $byStatus = $reports->byStatus($constrained);

        return SupplierReportRowResource::make(['total' => array_sum($byStatus), 'by_status' => $byStatus]);
    }

    /**
     * Supplier type by country, with how many of each are active.
     */
    public function typeCountry(Request $request, SupplierListing $listing, SupplierReports $reports): SupplierReportRowResource
    {
        [, , $constrained] = $this->scope($request, $listing);

        return SupplierReportRowResource::make(['rows' => $reports->typeByCountry($constrained)]);
    }

    /**
     * The supplier listing as a report: the same rows and filters as the list, with `meta.totals`
     * (count by status) over every matching row, not only this page.
     */
    public function listing(Request $request, SupplierListing $listing, SupplierReports $reports): AnonymousResourceCollection
    {
        Gate::authorize('viewReports', Supplier::class);

        /** @var OrganizationMember $user */
        $user = $request->user();
        $organization = Organization::query()->findOrFail($user->organizationId());
        $query = $listing->for($request, $user, $organization);

        $byStatus = $reports->byStatus($query->constrainedQuery());
        $page = $query->paginate();
        $this->prepare((new Supplier)->newCollection($page->items()), $user);

        return SupplierResource::collection($page)->additional(['meta' => ['totals' => [
            'suppliers' => array_sum($byStatus),
            'by_status' => $byStatus,
        ]]]);
    }

    /**
     * @return array{0: OrganizationMember, 1: Organization, 2: Builder<Supplier>}
     */
    private function scope(Request $request, SupplierListing $listing): array
    {
        Gate::authorize('viewReports', Supplier::class);

        /** @var OrganizationMember $user */
        $user = $request->user();
        $organization = Organization::query()->findOrFail($user->organizationId());

        return [$user, $organization, $listing->for($request, $user, $organization)->constrainedQuery()];
    }
}
