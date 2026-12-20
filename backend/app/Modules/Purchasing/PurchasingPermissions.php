<?php

namespace App\Modules\Purchasing;

use App\Modules\Shared\Authorization\PermissionDefinition;

final class PurchasingPermissions
{
    public const ORDERS_VIEW = 'purchase_orders.view';

    public const ORDERS_CREATE = 'purchase_orders.create';

    public const ORDERS_UPDATE = 'purchase_orders.update';

    public const ORDERS_SUBMIT = 'purchase_orders.submit';

    public const ORDERS_APPROVE = 'purchase_orders.approve';

    public const ORDERS_REJECT = 'purchase_orders.reject';

    public const ORDERS_CANCEL = 'purchase_orders.cancel';

    public const ORDERS_AMEND = 'purchase_orders.amend';

    public const GRN_VIEW = 'goods_receipts.view';

    public const GRN_CREATE = 'goods_receipts.create';

    public const GRN_SUBMIT = 'goods_receipts.submit';

    public const GRN_APPROVE = 'goods_receipts.approve';

    public const GRN_POST = 'goods_receipts.post';

    public const GRN_REVERSE = 'goods_receipts.reverse';

    public const INVOICES_VIEW = 'supplier_invoices.view';

    public const INVOICES_CREATE = 'supplier_invoices.create';

    public const INVOICES_SUBMIT = 'supplier_invoices.submit';

    public const INVOICES_APPROVE = 'supplier_invoices.approve';

    public const INVOICES_POST = 'supplier_invoices.post';

    public const INVOICES_REVERSE = 'supplier_invoices.reverse';

    public const PAYMENTS_VIEW = 'supplier_payments.view';

    public const PAYMENTS_CREATE = 'supplier_payments.create';

    public const PAYMENTS_APPROVE = 'supplier_payments.approve';

    public const PAYMENTS_POST = 'supplier_payments.post';

    public const PAYMENTS_ALLOCATE = 'supplier_payments.allocate';

    public const PAYMENTS_REVERSE = 'supplier_payments.reverse';

    public const PAYMENTS_VIEW_BANK = 'supplier_payments.view_bank_details';

    public const CREDIT_NOTES_VIEW = 'supplier_credit_notes.view';

    public const CREDIT_NOTES_CREATE = 'supplier_credit_notes.create';

    public const CREDIT_NOTES_APPROVE = 'supplier_credit_notes.approve';

    public const CREDIT_NOTES_POST = 'supplier_credit_notes.post';

    public const CREDIT_NOTES_REVERSE = 'supplier_credit_notes.reverse';

    public const REPORTS_VIEW = 'purchasing_reports.view';

    public const REPORTS_VIEW_COSTS = 'purchasing_reports.view_costs';

    public const REPORTS_VIEW_FINANCIALS = 'purchasing_reports.view_financials';

    /** Prices, discounts and totals on purchase orders, GRN costs and invoice amounts. */
    public const VIEW_PRICES = 'purchasing.view_prices';

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        $g = 'purchasing';

        return [
            new PermissionDefinition(self::ORDERS_VIEW, $g, 'View purchase orders'),
            new PermissionDefinition(self::ORDERS_CREATE, $g, 'Create purchase orders', 'Create drafts.'),
            new PermissionDefinition(self::ORDERS_UPDATE, $g, 'Edit draft purchase orders'),
            new PermissionDefinition(self::ORDERS_SUBMIT, $g, 'Submit purchase orders for approval'),
            new PermissionDefinition(self::ORDERS_APPROVE, $g, 'Approve purchase orders', 'Never one\'s own order (maker-checker).'),
            new PermissionDefinition(self::ORDERS_REJECT, $g, 'Reject purchase orders', 'Reason required.'),
            new PermissionDefinition(self::ORDERS_CANCEL, $g, 'Cancel or close purchase orders'),
            new PermissionDefinition(self::ORDERS_AMEND, $g, 'Amend approved purchase orders', 'Request a revision; another user approves it.'),
            new PermissionDefinition(self::GRN_VIEW, $g, 'View goods received notes'),
            new PermissionDefinition(self::GRN_CREATE, $g, 'Create goods received notes'),
            new PermissionDefinition(self::GRN_SUBMIT, $g, 'Submit goods received notes'),
            new PermissionDefinition(self::GRN_APPROVE, $g, 'Approve goods received notes', 'Never one\'s own receipt.'),
            new PermissionDefinition(self::GRN_POST, $g, 'Post goods received notes to stock'),
            new PermissionDefinition(self::GRN_REVERSE, $g, 'Reverse posted goods received notes'),
            new PermissionDefinition(self::INVOICES_VIEW, $g, 'View supplier invoices'),
            new PermissionDefinition(self::INVOICES_CREATE, $g, 'Create supplier invoices'),
            new PermissionDefinition(self::INVOICES_SUBMIT, $g, 'Submit supplier invoices for approval'),
            new PermissionDefinition(self::INVOICES_APPROVE, $g, 'Approve supplier invoices', 'Never one\'s own invoice; also approves matching exceptions.'),
            new PermissionDefinition(self::INVOICES_POST, $g, 'Post supplier invoices to the supplier account'),
            new PermissionDefinition(self::INVOICES_REVERSE, $g, 'Reverse posted supplier invoices'),
            new PermissionDefinition(self::PAYMENTS_VIEW, $g, 'View supplier payments'),
            new PermissionDefinition(self::PAYMENTS_CREATE, $g, 'Create supplier payments'),
            new PermissionDefinition(self::PAYMENTS_APPROVE, $g, 'Approve supplier payments', 'Never one\'s own payment.'),
            new PermissionDefinition(self::PAYMENTS_POST, $g, 'Post supplier payments and update cheque status'),
            new PermissionDefinition(self::PAYMENTS_ALLOCATE, $g, 'Allocate payments to invoices'),
            new PermissionDefinition(self::PAYMENTS_REVERSE, $g, 'Reverse supplier payments'),
            new PermissionDefinition(self::PAYMENTS_VIEW_BANK, $g, 'View payment bank details', 'Bank account and cheque references on payments.'),
            new PermissionDefinition(self::CREDIT_NOTES_VIEW, $g, 'View supplier credit notes'),
            new PermissionDefinition(self::CREDIT_NOTES_CREATE, $g, 'Create supplier credit notes'),
            new PermissionDefinition(self::CREDIT_NOTES_APPROVE, $g, 'Approve supplier credit notes', 'Never one\'s own credit note.'),
            new PermissionDefinition(self::CREDIT_NOTES_POST, $g, 'Post supplier credit notes'),
            new PermissionDefinition(self::CREDIT_NOTES_REVERSE, $g, 'Reverse supplier credit notes'),
            new PermissionDefinition(self::REPORTS_VIEW, $g, 'View purchasing reports'),
            new PermissionDefinition(self::REPORTS_VIEW_COSTS, $g, 'View costs in purchasing reports'),
            new PermissionDefinition(self::REPORTS_VIEW_FINANCIALS, $g, 'View financial values in purchasing reports', 'Payables, payments and outstanding balances.'),
            new PermissionDefinition(self::VIEW_PRICES, $g, 'View purchase prices and totals', 'Without it, documents show quantities only.'),
        ];
    }
}
