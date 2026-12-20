<?php

namespace App\Modules\Suppliers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Suppliers\Actions\ManageSupplierContacts;
use App\Modules\Suppliers\Http\Requests\SupplierContactRequest;
use App\Modules\Suppliers\Http\Resources\SupplierContactResource;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Models\SupplierContact;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class SupplierContactController extends Controller
{
    /**
     * List a supplier's contacts: the primary one first, then active, then inactive.
     */
    public function index(Supplier $supplier): AnonymousResourceCollection
    {
        Gate::authorize('viewContacts', $supplier);

        return SupplierContactResource::collection(
            $supplier->contacts()->orderByDesc('is_primary')->orderByDesc('is_active')->orderBy('name')->orderBy('id')->get(),
        );
    }

    /**
     * Add a contact. The first active contact becomes primary automatically.
     */
    public function store(SupplierContactRequest $request, Supplier $supplier, ManageSupplierContacts $action): SupplierContactResource
    {
        Gate::authorize('manageContacts', $supplier);

        $contact = $action->create($supplier, $request->validated(), (bool) $request->boolean('is_primary'));

        return SupplierContactResource::make($contact)->withMessage('Contact added.');
    }

    /**
     * Edit a contact's details.
     */
    public function update(SupplierContactRequest $request, Supplier $supplier, SupplierContact $contact, ManageSupplierContacts $action): SupplierContactResource
    {
        Gate::authorize('manageContacts', $supplier);

        return SupplierContactResource::make($action->update($contact, $request->validated()))->withMessage('Contact updated.');
    }

    /**
     * Make an active contact the primary one (the previous primary is demoted in the same transaction).
     */
    public function primary(Supplier $supplier, SupplierContact $contact, ManageSupplierContacts $action): SupplierContactResource
    {
        Gate::authorize('manageContacts', $supplier);

        return SupplierContactResource::make($action->setPrimary($contact))->withMessage('Primary contact changed.');
    }

    /**
     * Activate a contact.
     */
    public function activate(Supplier $supplier, SupplierContact $contact, ManageSupplierContacts $action): SupplierContactResource
    {
        Gate::authorize('manageContacts', $supplier);

        return SupplierContactResource::make($action->setActive($contact, true))->withMessage('Contact activated.');
    }

    /**
     * Deactivate a contact. It stays on record; a primary contact stops being primary.
     */
    public function deactivate(Supplier $supplier, SupplierContact $contact, ManageSupplierContacts $action): SupplierContactResource
    {
        Gate::authorize('manageContacts', $supplier);

        return SupplierContactResource::make($action->setActive($contact, false))->withMessage('Contact deactivated.');
    }
}
