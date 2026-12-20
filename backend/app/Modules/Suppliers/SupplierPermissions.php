<?php

namespace App\Modules\Suppliers;

use App\Modules\Shared\Authorization\PermissionDefinition;

final class SupplierPermissions
{
    public const VIEW = 'suppliers.view';

    public const CREATE = 'suppliers.create';

    public const UPDATE = 'suppliers.update';

    public const UPDATE_APPROVED = 'suppliers.update_approved';

    public const SUBMIT = 'suppliers.submit';

    public const APPROVE = 'suppliers.approve';

    public const REJECT = 'suppliers.reject';

    public const CHANGE_STATUS = 'suppliers.change_status';

    public const VIEW_CONTACTS = 'suppliers.view_contacts';

    public const MANAGE_CONTACTS = 'suppliers.manage_contacts';

    public const VIEW_DOCUMENTS = 'suppliers.view_documents';

    public const MANAGE_DOCUMENTS = 'suppliers.manage_documents';

    public const VIEW_TERMS = 'suppliers.view_terms';

    public const MANAGE_TERMS = 'suppliers.manage_terms';

    public const VIEW_BANK_DETAILS = 'suppliers.view_bank_details';

    public const MANAGE_BANK_DETAILS = 'suppliers.manage_bank_details';

    public const VIEW_ACCOUNTS = 'suppliers.view_accounts';

    public const MANAGE_ACCOUNTS = 'suppliers.manage_accounts';

    public const VIEW_BALANCES = 'suppliers.view_balances';

    public const VIEW_TRANSACTIONS = 'suppliers.view_transactions';

    public const VIEW_REPORTS = 'suppliers.view_reports';

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        return [
            new PermissionDefinition(self::VIEW, 'suppliers', 'View suppliers', 'Supplier list, profile, approval history and change history. Terms, bank details, documents and accounts need their own permissions.'),
            new PermissionDefinition(self::CREATE, 'suppliers', 'Register suppliers', 'Create a supplier as a draft.'),
            new PermissionDefinition(self::UPDATE, 'suppliers', 'Edit draft and rejected suppliers'),
            new PermissionDefinition(self::UPDATE_APPROVED, 'suppliers', 'Edit approved suppliers', 'Change the profile of suppliers that have already been approved.'),
            new PermissionDefinition(self::SUBMIT, 'suppliers', 'Submit suppliers for approval', 'Submit and resubmit.'),
            new PermissionDefinition(self::APPROVE, 'suppliers', 'Approve suppliers'),
            new PermissionDefinition(self::REJECT, 'suppliers', 'Reject suppliers', 'Requires a recorded reason.'),
            new PermissionDefinition(self::CHANGE_STATUS, 'suppliers', 'Activate / deactivate suppliers', 'Deactivation requires a recorded reason.'),
            new PermissionDefinition(self::VIEW_CONTACTS, 'suppliers', 'View supplier contacts'),
            new PermissionDefinition(self::MANAGE_CONTACTS, 'suppliers', 'Manage supplier contacts'),
            new PermissionDefinition(self::VIEW_DOCUMENTS, 'suppliers', 'View and download supplier documents'),
            new PermissionDefinition(self::MANAGE_DOCUMENTS, 'suppliers', 'Attach and remove supplier documents'),
            new PermissionDefinition(self::VIEW_TERMS, 'suppliers', 'View supplier commercial terms', 'Payment terms, credit limit, currency and terms history.'),
            new PermissionDefinition(self::MANAGE_TERMS, 'suppliers', 'Change supplier commercial terms', 'Each change creates a new effective-dated version.'),
            new PermissionDefinition(self::VIEW_BANK_DETAILS, 'suppliers', 'View supplier bank details', 'Full account numbers and IBAN. Without it only a masked number is shown.'),
            new PermissionDefinition(self::MANAGE_BANK_DETAILS, 'suppliers', 'Manage supplier bank details'),
            new PermissionDefinition(self::VIEW_ACCOUNTS, 'suppliers', 'View supplier accounts'),
            new PermissionDefinition(self::MANAGE_ACCOUNTS, 'suppliers', 'Edit supplier account notes', 'Balances can never be edited by hand.'),
            new PermissionDefinition(self::VIEW_BALANCES, 'suppliers', 'View supplier balances'),
            new PermissionDefinition(self::VIEW_TRANSACTIONS, 'suppliers', 'View supplier transactions and statements'),
            new PermissionDefinition(self::VIEW_REPORTS, 'suppliers', 'View supplier reports'),
        ];
    }
}
