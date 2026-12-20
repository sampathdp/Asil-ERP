<?php

namespace App\Modules\Suppliers\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Organization\Models\Organization;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Suppliers\Data\SupplierData;
use App\Modules\Suppliers\Data\SupplierTermsData;
use App\Modules\Suppliers\Enums\SupplierDocumentType;
use App\Modules\Suppliers\Enums\SupplierStatus;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Services\SupplierCodeAllocator;
use App\Modules\Suppliers\Services\SupplierStatusLog;
use App\Modules\Suppliers\SupplierPermissions;
use Illuminate\Support\Facades\DB;

/**
 * Registers suppliers (always as a draft) and edits their profile.
 *
 * - Registration allocates the supplier code and may carry the first terms,
 *   a bank account and documents, each of which goes through its own action.
 * - Profile edits never touch code, status or terms.
 * - A supplier under review is locked; an approved supplier needs
 *   suppliers.update_approved. Both rules are re-checked under the row lock.
 */
final class SaveSupplier
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly SupplierCodeAllocator $codes,
        private readonly SupplierStatusLog $log,
        private readonly ChangeSupplierTerms $terms,
        private readonly ManageSupplierBankAccounts $bankAccounts,
        private readonly ManageSupplierDocuments $documents,
    ) {}

    /**
     * @param  array<string, mixed>|null  $bankAccount
     * @param  list<array{file_id: string, document_type: string, title?: string|null}>  $documents
     */
    public function create(
        OrganizationMember $actor,
        SupplierData $data,
        ?SupplierTermsData $terms = null,
        ?array $bankAccount = null,
        array $documents = [],
    ): Supplier {
        $organization = Organization::query()->findOrFail($actor->organizationId());
        // Outside the transaction on purpose (see SupplierCodeAllocator::ensureSeries).
        $this->codes->ensureSeries($organization);

        return DB::transaction(function () use ($actor, $data, $terms, $bankAccount, $documents, $organization): Supplier {

            $supplier = new Supplier($data->profileAttributes());
            $supplier->organization_id = $organization->id;
            $supplier->code = $this->codes->next($organization);
            $supplier->status = SupplierStatus::Draft;
            $supplier->created_by = (int) $actor->getAuthIdentifier();
            $supplier->updated_by = (int) $actor->getAuthIdentifier();
            $supplier->save();

            $this->log->record($supplier, 'created', null, SupplierStatus::Draft, null, (int) $actor->getAuthIdentifier());
            $this->audit->record('supplier.created', 'suppliers', $supplier, [], $supplier->only([
                'code', 'name', 'supplier_type', 'business_registration_number', 'tax_registration_number', 'contact_person',
                'email', 'phone', 'secondary_phone', 'website', 'address_line1', 'address_line2', 'city', 'state_region',
                'postal_code', 'country_code', 'status',
            ]));

            if ($terms !== null) {
                $this->terms->handle($actor, $supplier, $terms, null);
            }
            if ($bankAccount !== null) {
                $this->bankAccounts->create($supplier, $bankAccount, true);
            }
            foreach ($documents as $document) {
                $this->documents->attach(
                    $actor, $supplier, $document['file_id'], SupplierDocumentType::from($document['document_type']),
                    $document['title'] ?? null, null, null,
                );
            }

            return $supplier->refresh();
        }, attempts: 3);
    }

    public function update(OrganizationMember $actor, Supplier $supplier, SupplierData $data): Supplier
    {
        return DB::transaction(function () use ($actor, $supplier, $data): Supplier {
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($supplier->id);

            if ($supplier->status === SupplierStatus::PendingApproval) {
                throw new BusinessRuleViolation('The supplier is under review and cannot be edited until it is approved or rejected.', 'SUPPLIER_LOCKED_FOR_REVIEW');
            }
            if ($supplier->status->isApproved() && ! $actor->can(SupplierPermissions::UPDATE_APPROVED)) {
                throw new BusinessRuleViolation(
                    'This supplier has been approved. Changing it requires permission to edit approved suppliers.',
                    'APPROVED_RECORD_LOCKED',
                    status: 403,
                );
            }

            $supplier->fill($data->profileAttributes());
            $supplier->updated_by = (int) $actor->getAuthIdentifier();
            $supplier->save();

            $this->audit->recordUpdate('supplier.updated', 'suppliers', $supplier, [
                'approved_record' => $supplier->status->isApproved(),
            ]);

            return $supplier->refresh();
        });
    }
}
