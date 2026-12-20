<?php

namespace Tests\Unit;

use App\Modules\Suppliers\Enums\LedgerDirection;
use App\Modules\Suppliers\Enums\LedgerEntryType;
use App\Modules\Suppliers\Enums\SupplierStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SupplierStatusTest extends TestCase
{
    /**
     * @return array<string, array{0: SupplierStatus, 1: list<SupplierStatus>}>
     */
    public static function transitions(): array
    {
        return [
            'draft' => [SupplierStatus::Draft, [SupplierStatus::PendingApproval]],
            'pending' => [SupplierStatus::PendingApproval, [SupplierStatus::Approved, SupplierStatus::Rejected]],
            'rejected' => [SupplierStatus::Rejected, [SupplierStatus::PendingApproval]],
            'approved' => [SupplierStatus::Approved, [SupplierStatus::Active]],
            'active' => [SupplierStatus::Active, [SupplierStatus::Inactive]],
            'inactive' => [SupplierStatus::Inactive, [SupplierStatus::Active]],
        ];
    }

    /**
     * @param  list<SupplierStatus>  $allowed
     */
    #[Test]
    #[DataProvider('transitions')]
    public function only_the_documented_transitions_are_allowed(SupplierStatus $from, array $allowed): void
    {
        foreach (SupplierStatus::cases() as $target) {
            $this->assertSame(in_array($target, $allowed, true), $from->canTransitionTo($target), "{$from->value} -> {$target->value}");
        }
    }

    #[Test]
    public function approval_is_the_gate_before_use(): void
    {
        $this->assertFalse(SupplierStatus::Draft->isApproved());
        $this->assertFalse(SupplierStatus::PendingApproval->isApproved());
        $this->assertFalse(SupplierStatus::Rejected->isApproved());
        $this->assertTrue(SupplierStatus::Approved->isApproved());
        $this->assertTrue(SupplierStatus::Active->isApproved());
        $this->assertTrue(SupplierStatus::Inactive->isApproved());
        $this->assertTrue(SupplierStatus::Draft->isEditableBeforeApproval());
        $this->assertFalse(SupplierStatus::PendingApproval->isEditableBeforeApproval());
    }

    #[Test]
    public function ledger_directions_follow_the_payables_convention(): void
    {
        $this->assertSame(LedgerDirection::Credit, LedgerEntryType::PurchaseInvoice->direction());
        $this->assertSame(LedgerDirection::Debit, LedgerEntryType::Payment->direction());
        $this->assertSame(LedgerDirection::Debit, LedgerEntryType::CreditNote->direction());
        $this->assertNull(LedgerEntryType::Reversal->direction());
        $this->assertSame(LedgerDirection::Debit, LedgerDirection::Credit->opposite());
        $this->assertTrue(LedgerEntryType::PurchaseInvoice->isNewLiability());
        $this->assertFalse(LedgerEntryType::Payment->isNewLiability());
    }
}
