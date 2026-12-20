<?php

namespace App\Modules\AccountsReceivable;

use App\Modules\Shared\Authorization\PermissionDefinition;

final class AccountsReceivablePermissions
{
    public const VIEW = 'receivables.view';

    public const VIEW_ALL = 'receivables.view_all';

    public const VIEW_DETAILS = 'receivables.view_details';

    public const POST_INVOICES = 'receivables.post_invoices';

    public const REVERSE_INVOICES = 'receivables.reverse_invoices';

    public const PAYMENTS_VIEW = 'customer_payments.view';

    public const PAYMENTS_CREATE = 'customer_payments.create';

    public const PAYMENTS_UPDATE = 'customer_payments.update';

    public const PAYMENTS_SUBMIT = 'customer_payments.submit';

    public const PAYMENTS_VERIFY_CASH = 'customer_payments.verify_cash';

    public const PAYMENTS_REJECT = 'customer_payments.reject';

    public const PAYMENTS_REVERSE = 'customer_payments.reverse';

    public const TRANSFERS_VIEW = 'bank_transfers.view';

    public const TRANSFERS_VERIFY = 'bank_transfers.verify';

    public const ALLOCATIONS_ALLOCATE = 'payment_allocations.allocate';

    public const ALLOCATIONS_REVERSE = 'payment_allocations.reverse';

    public const CHEQUES_VIEW = 'customer_cheques.view';

    public const CHEQUES_RECORD = 'customer_cheques.record';

    public const CHEQUES_DEPOSIT = 'customer_cheques.deposit';

    public const CHEQUES_CLEAR = 'customer_cheques.clear';

    public const CHEQUES_DISHONOUR = 'customer_cheques.dishonour';

    public const CREDITS_VIEW = 'customer_credit_postings.view';

    public const CREDITS_POST = 'customer_credit_postings.post';

    public const CREDITS_REVERSE = 'customer_credit_postings.reverse';

    public const CREDITS_ALLOCATE = 'customer_credit_postings.allocate';

    public const ADJUSTMENTS_VIEW = 'customer_adjustments.view';

    public const ADJUSTMENTS_CREATE = 'customer_adjustments.create';

    public const ADJUSTMENTS_APPROVE = 'customer_adjustments.approve';

    public const COLLECTIONS_VIEW = 'customer_collections.view';

    public const COLLECTIONS_SUBMIT = 'customer_collections.submit';

    public const COLLECTIONS_VERIFY = 'customer_collections.verify';

    public const COLLECTIONS_APPROVE_DISCREPANCY = 'customer_collections.approve_discrepancy';

    public const STATEMENTS_VIEW = 'customer_statements.view';

    public const STATEMENTS_EXPORT = 'customer_statements.export';

    public const REPORTS_VIEW = 'receivable_reports.view';

    public const REPORTS_EXPORT = 'receivable_reports.export';

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        return [
            new PermissionDefinition(self::VIEW, 'receivables', 'View customer receivable balances', 'Only the user\'s own customers unless view_all is also held.'),
            new PermissionDefinition(self::VIEW_ALL, 'receivables', 'View receivables of all customers and representatives'),
            new PermissionDefinition(self::VIEW_DETAILS, 'receivables', 'View receivable transactions and invoice-level detail'),
            new PermissionDefinition(self::POST_INVOICES, 'receivables', 'Post issued sales invoices to receivables'),
            new PermissionDefinition(self::REVERSE_INVOICES, 'receivables', 'Reverse an unsettled invoice posting', 'Reason required.'),

            new PermissionDefinition(self::PAYMENTS_VIEW, 'customer_payments', 'View customer payments'),
            new PermissionDefinition(self::PAYMENTS_CREATE, 'customer_payments', 'Record customer payments'),
            new PermissionDefinition(self::PAYMENTS_UPDATE, 'customer_payments', 'Edit draft customer payments'),
            new PermissionDefinition(self::PAYMENTS_SUBMIT, 'customer_payments', 'Submit customer payments for verification'),
            new PermissionDefinition(self::PAYMENTS_VERIFY_CASH, 'customer_payments', 'Verify cash and other receipts', 'Confirms the amount physically received.'),
            new PermissionDefinition(self::PAYMENTS_REJECT, 'customer_payments', 'Reject customer payments', 'Reason required.'),
            new PermissionDefinition(self::PAYMENTS_REVERSE, 'customer_payments', 'Reverse verified customer payments', 'Reason required.'),

            new PermissionDefinition(self::TRANSFERS_VIEW, 'bank_transfers', 'View customer bank transfers'),
            new PermissionDefinition(self::TRANSFERS_VERIFY, 'bank_transfers', 'Verify customer bank transfers', 'Confirms the money reached the bank.'),

            new PermissionDefinition(self::ALLOCATIONS_ALLOCATE, 'payment_allocations', 'Allocate payments to invoices'),
            new PermissionDefinition(self::ALLOCATIONS_REVERSE, 'payment_allocations', 'Reverse payment allocations', 'Reason required.'),

            new PermissionDefinition(self::CHEQUES_VIEW, 'customer_cheques', 'View customer cheques'),
            new PermissionDefinition(self::CHEQUES_RECORD, 'customer_cheques', 'Record and edit received cheques'),
            new PermissionDefinition(self::CHEQUES_DEPOSIT, 'customer_cheques', 'Record cheque deposits'),
            new PermissionDefinition(self::CHEQUES_CLEAR, 'customer_cheques', 'Confirm cheque clearance', 'A cleared cheque reduces the receivable.'),
            new PermissionDefinition(self::CHEQUES_DISHONOUR, 'customer_cheques', 'Record dishonoured cheques', 'Reason required.'),

            new PermissionDefinition(self::CREDITS_VIEW, 'customer_credit_postings', 'View customer credit-note postings'),
            new PermissionDefinition(self::CREDITS_POST, 'customer_credit_postings', 'Post issued credit notes to receivables', 'Never the person who issued the note.'),
            new PermissionDefinition(self::CREDITS_REVERSE, 'customer_credit_postings', 'Reverse credit-note postings', 'Reason required.'),
            new PermissionDefinition(self::CREDITS_ALLOCATE, 'customer_credit_postings', 'Allocate posted credits to invoices'),

            new PermissionDefinition(self::ADJUSTMENTS_VIEW, 'customer_adjustments', 'View customer account adjustments'),
            new PermissionDefinition(self::ADJUSTMENTS_CREATE, 'customer_adjustments', 'Request customer account adjustments'),
            new PermissionDefinition(self::ADJUSTMENTS_APPROVE, 'customer_adjustments', 'Approve or reject customer account adjustments', 'Never one\'s own request.'),

            new PermissionDefinition(self::COLLECTIONS_VIEW, 'customer_collections', 'View collections'),
            new PermissionDefinition(self::COLLECTIONS_SUBMIT, 'customer_collections', 'Record and submit collections from customers'),
            new PermissionDefinition(self::COLLECTIONS_VERIFY, 'customer_collections', 'Verify or reject submitted collections'),
            new PermissionDefinition(self::COLLECTIONS_APPROVE_DISCREPANCY, 'customer_collections', 'Resolve collection discrepancies'),

            new PermissionDefinition(self::STATEMENTS_VIEW, 'customer_statements', 'View customer statements'),
            new PermissionDefinition(self::STATEMENTS_EXPORT, 'customer_statements', 'Print and export customer statements'),

            new PermissionDefinition(self::REPORTS_VIEW, 'receivable_reports', 'View receivable reports'),
            new PermissionDefinition(self::REPORTS_EXPORT, 'receivable_reports', 'Export receivable reports'),
        ];
    }
}
