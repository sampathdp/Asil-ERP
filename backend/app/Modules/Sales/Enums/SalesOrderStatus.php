<?php

namespace App\Modules\Sales\Enums;

use App\Modules\Shared\Domain\StateMachine\EnforcesTransitions;
use App\Modules\Shared\Domain\StateMachine\TransitionsState;

/**
 * draft -> submitted -> approved -> (partially_reserved | reserved) -> picking
 * -> (partially_)dispatched -> (partially_)invoiced -> invoiced -> completed.
 * Header status after approval is derived from line progress by SalesOrderProgress.
 */
enum SalesOrderStatus: string implements TransitionsState
{
    use EnforcesTransitions;

    case Draft = 'draft';
    case Submitted = 'submitted';
    case Approved = 'approved';
    case PartiallyReserved = 'partially_reserved';
    case Reserved = 'reserved';
    case Picking = 'picking';
    case PartiallyDispatched = 'partially_dispatched';
    case Dispatched = 'dispatched';
    case PartiallyInvoiced = 'partially_invoiced';
    case Invoiced = 'invoiced';
    case Completed = 'completed';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    /** @return list<self> */
    public static function fulfilment(): array
    {
        return [self::Approved, self::PartiallyReserved, self::Reserved, self::Picking, self::PartiallyDispatched, self::Dispatched, self::PartiallyInvoiced, self::Invoiced];
    }

    public function allowedTransitions(): array
    {
        $flow = [self::Approved, self::PartiallyReserved, self::Reserved, self::Picking, self::PartiallyDispatched, self::Dispatched, self::PartiallyInvoiced, self::Invoiced, self::Completed];

        return match ($this) {
            self::Draft => [self::Submitted, self::Cancelled],
            self::Submitted => [self::Approved, self::Rejected, self::Draft, self::Cancelled],
            self::Approved, self::PartiallyReserved, self::Reserved, self::Picking => array_merge($flow, [self::Cancelled]),
            self::PartiallyDispatched, self::Dispatched, self::PartiallyInvoiced, self::Invoiced => $flow,
            self::Completed, self::Rejected, self::Cancelled => [],
        };
    }

    public function isEditable(): bool
    {
        return $this === self::Draft;
    }

    /** Approved and not yet fully dispatched: can still be reserved or revised. */
    public function acceptsReservation(): bool
    {
        return in_array($this, [self::Approved, self::PartiallyReserved, self::Reserved, self::Picking, self::PartiallyDispatched], true);
    }

    public function isRevisable(): bool
    {
        return in_array($this, self::fulfilment(), true);
    }

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
