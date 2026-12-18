<?php

namespace App\Modules\Customers\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Customers\CustomerPermissions;
use App\Modules\Customers\Data\CustomerData;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\CustomerRepresentativeAssignment;
use App\Modules\Customers\Services\AssignableRepresentatives;
use App\Modules\Files\Enums\FileCategory;
use App\Modules\Files\Services\FileAttachments;
use App\Modules\Organization\Models\Organization;
use App\Modules\Organization\Settings\OrganizationSettingKey;
use App\Modules\Organization\Settings\OrganizationSettings;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Domain\Approval\ApprovalStatus;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Shared\Support\Amounts;
use App\Modules\System\Enums\DocumentType;
use App\Modules\System\Services\DocumentNumberGenerator;
use Illuminate\Support\Facades\DB;

/**
 * Registers customers and edits their profile.
 *
 * - Registration allocates the shop code, records the proposed credit terms
 *   (reviewed at approval) and the initial representative assignment.
 * - Profile edits never touch the representative, credit terms or status.
 * - Approved customers can only be edited with customers.update_approved; the
 *   rule is re-checked under the row lock so an approval that commits between
 *   the policy check and the save cannot be bypassed.
 */
final class SaveCustomer
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly DocumentNumberGenerator $numbers,
        private readonly FileAttachments $files,
        private readonly AssignableRepresentatives $representatives,
        private readonly OrganizationSettings $settings,
    ) {}

    public function create(
        OrganizationMember $actor,
        CustomerData $data,
        ?string $salesRepUlid,
        ?string $creditLimit,
        ?int $creditPeriodDays,
    ): Customer {
        return DB::transaction(function () use ($actor, $data, $salesRepUlid, $creditLimit, $creditPeriodDays): Customer {
            $organization = Organization::query()->findOrFail($actor->organizationId());
            $rep = $this->representatives->resolve($organization->id, $salesRepUlid);

            $customer = new Customer($data->profileAttributes());
            $customer->organization_id = $organization->id;
            $customer->currency_code = $organization->base_currency;
            $customer->credit_limit = Amounts::parse($creditLimit ?? '0', $organization->base_currency);
            $customer->credit_period_days = $creditPeriodDays
                ?? (int) $this->settings->get($organization, OrganizationSettingKey::DefaultCreditDays);
            $customer->sales_representative_id = $rep?->id;
            $customer->br_document_file_id = $this->files->resolve(
                $data->brDocumentUlid, FileCategory::BusinessRegistration, $actor, 'br_document_id'
            );
            $customer->owner_nic_file_id = $this->files->resolve(
                $data->ownerNicDocumentUlid, FileCategory::IdentityDocument, $actor, 'owner_nic_document_id'
            );
            $customer->status = ApprovalStatus::PendingApproval;
            $customer->created_by = (int) $actor->getAuthIdentifier();
            $customer->code = $this->numbers->next($organization, DocumentType::ShopReference);
            $customer->save();

            if ($rep !== null) {
                CustomerRepresentativeAssignment::query()->create([
                    'customer_id' => $customer->id,
                    'from_sales_representative_id' => null,
                    'to_sales_representative_id' => $rep->id,
                    'reason' => 'Initial assignment at registration.',
                    'assigned_by' => (int) $actor->getAuthIdentifier(),
                ]);
            }

            $this->audit->record('customer.registered', 'customers', $customer, [], [
                ...$customer->only([
                    'code', 'shop_name', 'owner_name', 'br_number', 'owner_nic_number', 'address_line1',
                    'address_line2', 'city', 'district', 'latitude', 'longitude', 'phone', 'email',
                    'whatsapp_number', 'br_document_file_id', 'owner_nic_file_id', 'credit_period_days', 'status',
                ]),
                'credit_limit' => (string) $customer->credit_limit->getAmount(),
                'currency_code' => $customer->currency_code,
                'sales_representative' => $rep?->code,
            ]);

            return $customer;
        });
    }

    public function update(OrganizationMember $actor, Customer $customer, CustomerData $data): Customer
    {
        return DB::transaction(function () use ($actor, $customer, $data): Customer {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);

            if ($customer->status->isApproved() && ! $actor->can(CustomerPermissions::UPDATE_APPROVED)) {
                throw new BusinessRuleViolation(
                    'This customer has been approved. Changing it requires permission to edit approved customers.',
                    'APPROVED_RECORD_LOCKED',
                    status: 403,
                );
            }

            $customer->fill($data->profileAttributes());
            $customer->br_document_file_id = $this->files->resolve(
                $data->brDocumentUlid, FileCategory::BusinessRegistration, $actor, 'br_document_id', $customer->br_document_file_id
            );
            $customer->owner_nic_file_id = $this->files->resolve(
                $data->ownerNicDocumentUlid, FileCategory::IdentityDocument, $actor, 'owner_nic_document_id', $customer->owner_nic_file_id
            );
            $customer->save();

            $this->audit->recordUpdate('customer.updated', 'customers', $customer, [
                'approved_record' => $customer->status->isApproved(),
            ]);

            return $customer;
        });
    }
}
