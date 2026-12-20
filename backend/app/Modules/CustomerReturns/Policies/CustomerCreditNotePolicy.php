<?php

namespace App\Modules\CustomerReturns\Policies;

use App\Modules\CustomerReturns\CustomerReturnsPermissions as P;
use App\Modules\CustomerReturns\Models\CustomerCreditNote;
use App\Modules\Inventory\Policies\ScopesToWarehouses;
use App\Modules\Sales\Services\SalesScope;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

/** A credit note inherits the visibility of its return (representative and warehouse). */
class CustomerCreditNotePolicy
{
    use ScopesToWarehouses;

    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::CREDIT_NOTES_VIEW);
    }

    public function view(OrganizationMember $user, CustomerCreditNote $note): Response
    {
        return $this->scoped($user, $note, P::CREDIT_NOTES_VIEW);
    }

    public function issue(OrganizationMember $user, CustomerCreditNote $note): Response
    {
        return $this->scoped($user, $note, P::CREDIT_NOTES_ISSUE);
    }

    public function cancel(OrganizationMember $user, CustomerCreditNote $note): Response
    {
        return $this->scoped($user, $note, P::CREDIT_NOTES_CANCEL);
    }

    private function scoped(OrganizationMember $user, CustomerCreditNote $note, string $permission): Response
    {
        if (! SalesScope::coversDocument($user, $note->organization_id, $note->sales_representative_id, $note->created_by)) {
            return Response::denyAsNotFound();
        }

        return $this->inScope($user, $note->organization_id, [(int) $note->customerReturn()->value('warehouse_id')], $permission);
    }
}
