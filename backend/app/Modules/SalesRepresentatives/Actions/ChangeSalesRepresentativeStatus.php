<?php

namespace App\Modules\SalesRepresentatives\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\SalesRepresentatives\Models\SalesRepresentative;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Domain\Approval\ApprovalStatus;
use App\Modules\Shared\Domain\StateMachine\InvalidStateTransition;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Approval and activation workflow (see ApprovalStatus). Each operation names
 * the exact state it starts from, so "activate" can never be used to skip
 * approval of a pending registration.
 */
final class ChangeSalesRepresentativeStatus
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function approve(SalesRepresentative $rep, OrganizationMember $actor): SalesRepresentative
    {
        return $this->transition($rep, ApprovalStatus::PendingApproval, ApprovalStatus::Active, 'sales_rep.approved', null,
            function (SalesRepresentative $rep) use ($actor): void {
                $rep->approved_by = (int) $actor->getAuthIdentifier();
                $rep->approved_at = now();
            });
    }

    public function reject(SalesRepresentative $rep, string $reason): SalesRepresentative
    {
        return $this->transition($rep, ApprovalStatus::PendingApproval, ApprovalStatus::Rejected, 'sales_rep.rejected', $reason);
    }

    public function resubmit(SalesRepresentative $rep): SalesRepresentative
    {
        return $this->transition($rep, ApprovalStatus::Rejected, ApprovalStatus::PendingApproval, 'sales_rep.resubmitted', null);
    }

    public function deactivate(SalesRepresentative $rep, string $reason): SalesRepresentative
    {
        return $this->transition($rep, ApprovalStatus::Active, ApprovalStatus::Inactive, 'sales_rep.deactivated', $reason);
    }

    public function activate(SalesRepresentative $rep): SalesRepresentative
    {
        return $this->transition($rep, ApprovalStatus::Inactive, ApprovalStatus::Active, 'sales_rep.activated', null);
    }

    /**
     * @param  (Closure(SalesRepresentative): void)|null  $apply
     */
    private function transition(
        SalesRepresentative $rep,
        ApprovalStatus $from,
        ApprovalStatus $to,
        string $event,
        ?string $reason,
        ?Closure $apply = null,
    ): SalesRepresentative {
        return DB::transaction(function () use ($rep, $from, $to, $event, $reason, $apply): SalesRepresentative {
            $rep = SalesRepresentative::query()->lockForUpdate()->findOrFail($rep->id);

            if ($rep->status !== $from) {
                throw InvalidStateTransition::between($rep->status, $to);
            }
            $rep->status->assertCanTransitionTo($to);

            $rep->status = $to;
            $rep->status_reason = $reason;
            if ($apply !== null) {
                $apply($rep);
            }
            $rep->save();

            $this->audit->recordUpdate($event, 'sales_representatives', $rep, $reason === null ? [] : ['reason' => $reason]);

            return $rep;
        });
    }
}
