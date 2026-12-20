<?php

namespace App\Modules\CustomerReturns;

use App\Modules\Shared\Authorization\PermissionDefinition;

final class CustomerReturnsPermissions
{
    public const VIEW = 'customer_returns.view';

    /** Returns of customers assigned to other representatives. */
    public const VIEW_ALL = 'customer_returns.view_all';

    public const CREATE = 'customer_returns.create';

    public const UPDATE = 'customer_returns.update';

    public const SUBMIT = 'customer_returns.submit';

    public const APPROVE = 'customer_returns.approve';

    public const REJECT = 'customer_returns.reject';

    public const CANCEL = 'customer_returns.cancel';

    public const RECEIVE = 'customer_returns.receive';

    public const INSPECT = 'customer_returns.inspect';

    public const DISPOSE = 'customer_returns.dispose';

    public const VIEW_COSTS = 'customer_returns.view_costs';

    public const REASONS_MANAGE = 'customer_return_reasons.manage';

    public const CREDIT_NOTES_VIEW = 'customer_credit_notes.view';

    public const CREDIT_NOTES_CREATE = 'customer_credit_notes.create';

    public const CREDIT_NOTES_ISSUE = 'customer_credit_notes.issue';

    public const CREDIT_NOTES_CANCEL = 'customer_credit_notes.cancel';

    public const REPORTS_VIEW = 'customer_return_reports.view';

    public const REPORTS_VIEW_FINANCIALS = 'customer_return_reports.view_financials';

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        $g = 'customer_returns';

        return [
            new PermissionDefinition(self::VIEW, $g, 'View customer returns', 'Only returns of one\'s own customers unless view_all is also held.'),
            new PermissionDefinition(self::VIEW_ALL, $g, 'View customer returns of all representatives'),
            new PermissionDefinition(self::CREATE, $g, 'Create customer returns'),
            new PermissionDefinition(self::UPDATE, $g, 'Edit draft customer returns'),
            new PermissionDefinition(self::SUBMIT, $g, 'Submit customer returns for approval'),
            new PermissionDefinition(self::APPROVE, $g, 'Approve customer returns', 'Never one\'s own return.'),
            new PermissionDefinition(self::REJECT, $g, 'Reject customer returns', 'Reason required.'),
            new PermissionDefinition(self::CANCEL, $g, 'Cancel customer returns', 'Releases the returnable quantity.'),
            new PermissionDefinition(self::RECEIVE, $g, 'Record the goods received from the customer'),
            new PermissionDefinition(self::INSPECT, $g, 'Inspect returned goods and decide their disposition'),
            new PermissionDefinition(self::DISPOSE, $g, 'Post inspected returns to stock', 'Moves stock. Never the inspector of the same return.'),
            new PermissionDefinition(self::VIEW_COSTS, $g, 'View costs on customer returns', 'The original dispatch cost used to value restocked goods.'),
            new PermissionDefinition(self::REASONS_MANAGE, $g, 'Manage return reasons'),
            new PermissionDefinition(self::CREDIT_NOTES_VIEW, $g, 'View customer credit notes'),
            new PermissionDefinition(self::CREDIT_NOTES_CREATE, $g, 'Create customer credit notes from completed returns'),
            new PermissionDefinition(self::CREDIT_NOTES_ISSUE, $g, 'Issue customer credit notes'),
            new PermissionDefinition(self::CREDIT_NOTES_CANCEL, $g, 'Cancel customer credit notes'),
            new PermissionDefinition(self::REPORTS_VIEW, $g, 'View customer return reports'),
            new PermissionDefinition(self::REPORTS_VIEW_FINANCIALS, $g, 'View financial values in customer return reports'),
        ];
    }
}
