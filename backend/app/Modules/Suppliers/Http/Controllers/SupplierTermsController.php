<?php

namespace App\Modules\Suppliers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Suppliers\Actions\ChangeSupplierTerms;
use App\Modules\Suppliers\Data\SupplierTermsData;
use App\Modules\Suppliers\Http\Requests\ChangeSupplierTermsRequest;
use App\Modules\Suppliers\Http\Resources\SupplierTermsResource;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Services\SupplierTermsResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class SupplierTermsController extends Controller
{
    /**
     * The terms in force today, and versions scheduled to start later.
     */
    public function show(Supplier $supplier, SupplierTermsResolver $resolver): SupplierTermsResource
    {
        Gate::authorize('viewTerms', $supplier);

        $current = $resolver->current($supplier);
        abort_if($current === null, 404, 'This supplier has no commercial terms yet.');

        $current->load('author:id,ulid,name');
        $current->setAttribute('is_current', true);

        return SupplierTermsResource::make($current)->additional([
            'meta' => ['scheduled' => SupplierTermsResource::collection($resolver->scheduled($supplier))->resolve()],
        ]);
    }

    /**
     * Every version of the terms, newest first (append-only history).
     */
    public function history(Request $request, Supplier $supplier, SupplierTermsResolver $resolver): AnonymousResourceCollection
    {
        Gate::authorize('viewTerms', $supplier);

        $page = ListQuery::for($supplier->terms()->getQuery()->with('author:id,ulid,name'), $request)
            ->sorts(['effective_from' => 'effective_from', 'created_at' => 'created_at'], ['-effective_from'])
            ->paginate();

        $currentId = $resolver->current($supplier)?->id;
        foreach ($page->items() as $row) {
            $row->setAttribute('is_current', $row->id === $currentId);
        }

        return SupplierTermsResource::collection($page);
    }

    /**
     * Save new terms as a new effective-dated version (reason required for an approved supplier).
     * Earlier versions are never changed.
     */
    public function update(ChangeSupplierTermsRequest $request, Supplier $supplier, ChangeSupplierTerms $action): SupplierTermsResource
    {
        Gate::authorize('manageTerms', $supplier);

        /** @var OrganizationMember $user */
        $user = $request->user();
        $validated = $request->validated();
        $reason = isset($validated['reason']) ? trim((string) $validated['reason']) : null;

        $terms = $action->handle($user, $supplier, SupplierTermsData::fromValidated($validated), $reason);
        $terms->load('author:id,ulid,name');

        return SupplierTermsResource::make($terms)->withMessage('Terms saved.');
    }
}
