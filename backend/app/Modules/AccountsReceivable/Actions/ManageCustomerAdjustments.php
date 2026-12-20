<?php

namespace App\Modules\AccountsReceivable\Actions;

use App\Modules\AccountsReceivable\Enums\AdjustmentStatus;
use App\Modules\AccountsReceivable\Enums\AdjustmentType;
use App\Modules\AccountsReceivable\Models\CollectionDiscrepancy;
use App\Modules\AccountsReceivable\Models\CustomerAdjustment;
use App\Modules\AccountsReceivable\Services\ArScope;
use App\Modules\AccountsReceivable\Services\ReceivableLedger;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Customers\Models\Customer;
use App\Modules\Files\Models\FileRecord;
use App\Modules\Inventory\Services\BusinessDates;
use App\Modules\Sales\Services\SalesNumbers;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\System\Enums\DocumentType;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Controlled customer account adjustments (opening balance, debit, credit).
 * Nobody types a balance: a request is made, a DIFFERENT user approves it, and
 * approval posts one ledger entry. Write-offs and bad-debt treatment are
 * deferred until accounting approves them (ADR-063).
 */
final class ManageCustomerAdjustments
{
    public function __construct(
        private readonly SalesNumbers $numbers,
        private readonly ReceivableLedger $ledger,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(OrganizationMember $actor, array $data): CustomerAdjustment
    {
        $this->numbers->ensureSeries($actor->organizationId(), DocumentType::CustomerAdjustment);

        return DB::transaction(function () use ($actor, $data): CustomerAdjustment {
            $customer = Customer::query()->where('organization_id', $actor->organizationId())->where('ulid', (string) $data['customer_id'])->first();
            if ($customer === null || ! ArScope::coversCustomer($actor, $customer)) {
                throw ValidationException::withMessages(['customer_id' => 'The selected customer was not found.']);
            }
            $type = AdjustmentType::from((string) $data['adjustment_type']);
            $amount = (string) BigDecimal::of((string) $data['amount'])->toScale(4);
            if (! BigDecimal::of($amount)->isPositive()) {
                throw new BusinessRuleViolation('The amount must be greater than zero.', 'AMOUNT_INVALID', ['amount' => ['Enter an amount above zero.']]);
            }
            $date = (string) $data['adjustment_date'];
            BusinessDates::assertNotFuture($actor->organizationId(), $date, 'adjustment_date');
            if ($type === AdjustmentType::OpeningBalance && DB::table('customer_receivable_entries')->where('customer_id', $customer->id)->where('entry_type', 'opening_balance')->exists()) {
                throw new BusinessRuleViolation('This customer already has an opening balance; use an adjustment instead.', 'OPENING_BALANCE_EXISTS', status: 409);
            }
            $file = null;
            if (! empty($data['document_file_id'])) {
                $file = FileRecord::query()->where('organization_id', $actor->organizationId())->where('ulid', (string) $data['document_file_id'])->value('id');
                if ($file === null) {
                    throw ValidationException::withMessages(['document_file_id' => 'The uploaded file was not found.']);
                }
            }

            $adjustment = new CustomerAdjustment([
                'number' => $this->numbers->next($actor->organizationId(), DocumentType::CustomerAdjustment),
                'adjustment_type' => $type,
                'currency_code' => $customer->currency_code,
                'amount' => $amount,
                'adjustment_date' => $date,
                'reason' => trim((string) $data['reason']),
                'status' => AdjustmentStatus::Pending,
            ]);
            $adjustment->organization_id = $actor->organizationId();
            $adjustment->branch_id = $actor->branchId();
            $adjustment->customer_id = $customer->id;
            $adjustment->document_file_id = $file;
            $adjustment->created_by = (int) $actor->getAuthIdentifier();
            $adjustment->save();
            $this->audit->record('customer_adjustment.created', 'accounts_receivable', $adjustment, [], $adjustment->only(['number', 'adjustment_type', 'amount', 'reason']));

            return $adjustment;
        }, attempts: 3);
    }

    public function approve(OrganizationMember $actor, CustomerAdjustment $adjustment): CustomerAdjustment
    {
        return DB::transaction(function () use ($actor, $adjustment): CustomerAdjustment {
            $adjustment = CustomerAdjustment::query()->lockForUpdate()->findOrFail($adjustment->id);
            if ($adjustment->organization_id !== $actor->organizationId()) {
                throw new BusinessRuleViolation('Not found.', 'NOT_FOUND', [], 404);
            }
            if ($adjustment->status !== AdjustmentStatus::Pending) {
                throw new BusinessRuleViolation('This adjustment has already been decided.', 'ADJUSTMENT_DECIDED', status: 409);
            }
            if ($adjustment->created_by === (int) $actor->getAuthIdentifier()) {
                throw new BusinessRuleViolation('An adjustment must be approved by someone other than the person who requested it.', 'SELF_APPROVAL', [], 403);
            }
            $customer = Customer::query()->findOrFail($adjustment->customer_id);
            $entry = $this->ledger->post(
                $customer, $adjustment->adjustment_type->entryType(), $adjustment->amount, $adjustment->currency_code,
                'customer_adjustment', $adjustment->id, Carbon::parse($adjustment->adjustment_date->toDateString()), $actor,
                [
                    'number' => $adjustment->number, 'description' => $adjustment->reason, 'branch_id' => $adjustment->branch_id,
                    'sales_representative_id' => $customer->sales_representative_id,
                    'due_date' => $adjustment->adjustment_type === AdjustmentType::Credit ? null : $adjustment->adjustment_date->toDateString(),
                    'posting_date' => BusinessDates::today($adjustment->organization_id),
                ],
            );
            $adjustment->status = AdjustmentStatus::Approved;
            $adjustment->approved_by = (int) $actor->getAuthIdentifier();
            $adjustment->approved_at = now();
            $adjustment->ledger_entry_id = $entry->id;
            $adjustment->save();
            $this->audit->recordUpdate('customer_adjustment.approved', 'accounts_receivable', $adjustment, ['entry' => $entry->ulid]);

            return $adjustment;
        }, attempts: 3);
    }

    public function reject(OrganizationMember $actor, CustomerAdjustment $adjustment, string $reason): CustomerAdjustment
    {
        return DB::transaction(function () use ($actor, $adjustment, $reason): CustomerAdjustment {
            $adjustment = CustomerAdjustment::query()->lockForUpdate()->findOrFail($adjustment->id);
            if ($adjustment->status !== AdjustmentStatus::Pending) {
                throw new BusinessRuleViolation('This adjustment has already been decided.', 'ADJUSTMENT_DECIDED', status: 409);
            }
            $adjustment->status = AdjustmentStatus::Rejected;
            $adjustment->status_reason = $reason;
            $adjustment->approved_by = (int) $actor->getAuthIdentifier();
            $adjustment->approved_at = now();
            $adjustment->save();
            $this->audit->recordUpdate('customer_adjustment.rejected', 'accounts_receivable', $adjustment, ['reason' => $reason]);

            return $adjustment;
        });
    }

    public function resolveDiscrepancy(OrganizationMember $actor, CollectionDiscrepancy $discrepancy, string $resolution): CollectionDiscrepancy
    {
        return DB::transaction(function () use ($actor, $discrepancy, $resolution): CollectionDiscrepancy {
            $discrepancy = CollectionDiscrepancy::query()->lockForUpdate()->findOrFail($discrepancy->id);
            if ($discrepancy->status !== CollectionDiscrepancy::OPEN) {
                throw new BusinessRuleViolation('This discrepancy has already been resolved.', 'DISCREPANCY_RESOLVED', status: 409);
            }
            $discrepancy->status = CollectionDiscrepancy::RESOLVED;
            $discrepancy->resolution = $resolution;
            $discrepancy->resolved_by = (int) $actor->getAuthIdentifier();
            $discrepancy->resolved_at = now();
            $discrepancy->save();
            $this->audit->recordUpdate('customer_collection.discrepancy_resolved', 'accounts_receivable', $discrepancy, ['resolution' => $resolution]);

            return $discrepancy;
        });
    }
}
