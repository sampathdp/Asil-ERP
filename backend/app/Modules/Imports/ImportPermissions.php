<?php

namespace App\Modules\Imports;

use App\Modules\Shared\Authorization\PermissionDefinition;

/**
 * Permission names follow the registry rule (<resource>.<action>, one dot).
 */
final class ImportPermissions
{
    public const SHIPMENTS_VIEW = 'import_shipments.view';

    public const SHIPMENTS_CREATE = 'import_shipments.create';

    public const SHIPMENTS_UPDATE = 'import_shipments.update';

    public const SHIPMENTS_SUBMIT = 'import_shipments.submit';

    public const SHIPMENTS_APPROVE = 'import_shipments.approve';

    public const SHIPMENTS_MANAGE_ITEMS = 'import_shipments.manage_items';

    public const SHIPMENTS_MANAGE_STATUS = 'import_shipments.manage_status';

    public const SHIPMENTS_MANAGE_DOCUMENTS = 'import_shipments.manage_documents';

    public const SHIPMENTS_VIEW_FINANCIALS = 'import_shipments.view_financials';

    public const COSTS_VIEW = 'import_costs.view';

    public const COSTS_MANAGE = 'import_costs.manage';

    public const COSTS_REVIEW = 'import_costs.review';

    public const COSTS_MANAGE_CATEGORIES = 'import_costs.manage_categories';

    public const RATES_VIEW = 'import_exchange_rates.view';

    public const RATES_MANAGE = 'import_exchange_rates.manage';

    public const RATES_APPROVE = 'import_exchange_rates.approve';

    public const LANDED_VIEW = 'landed_costs.view';

    public const LANDED_CREATE = 'landed_costs.create';

    public const LANDED_SUBMIT = 'landed_costs.submit';

    public const LANDED_APPROVE = 'landed_costs.approve';

    public const LANDED_POST = 'landed_costs.post';

    public const LANDED_REVERSE = 'landed_costs.reverse';

    public const REPORTS_VIEW = 'import_reports.view';

    public const REPORTS_VIEW_FINANCIALS = 'import_reports.view_financials';

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        $g = 'imports';

        return [
            new PermissionDefinition(self::SHIPMENTS_VIEW, $g, 'View import shipments'),
            new PermissionDefinition(self::SHIPMENTS_CREATE, $g, 'Create import shipments'),
            new PermissionDefinition(self::SHIPMENTS_UPDATE, $g, 'Edit import shipments', 'Draft shipments, and tracking details afterwards.'),
            new PermissionDefinition(self::SHIPMENTS_SUBMIT, $g, 'Submit import shipments for approval'),
            new PermissionDefinition(self::SHIPMENTS_APPROVE, $g, 'Approve import shipments', 'Never one\'s own shipment (maker-checker).'),
            new PermissionDefinition(self::SHIPMENTS_MANAGE_ITEMS, $g, 'Manage shipment items, order links and receipt links'),
            new PermissionDefinition(self::SHIPMENTS_MANAGE_STATUS, $g, 'Move shipments through the transit, customs and closing steps'),
            new PermissionDefinition(self::SHIPMENTS_MANAGE_DOCUMENTS, $g, 'Attach and remove shipment documents'),
            new PermissionDefinition(self::SHIPMENTS_VIEW_FINANCIALS, $g, 'View shipment prices and values', 'Foreign-currency prices, line values and linked invoices.'),
            new PermissionDefinition(self::COSTS_VIEW, $g, 'View import costs', 'Freight, customs and other charges.'),
            new PermissionDefinition(self::COSTS_MANAGE, $g, 'Record and cancel import costs'),
            new PermissionDefinition(self::COSTS_REVIEW, $g, 'Review cost classification', 'Confirm whether a charge enters inventory cost.'),
            new PermissionDefinition(self::COSTS_MANAGE_CATEGORIES, $g, 'Manage import cost categories'),
            new PermissionDefinition(self::RATES_VIEW, $g, 'View exchange rates'),
            new PermissionDefinition(self::RATES_MANAGE, $g, 'Record exchange rates'),
            new PermissionDefinition(self::RATES_APPROVE, $g, 'Approve exchange rates', 'Never one\'s own rate.'),
            new PermissionDefinition(self::LANDED_VIEW, $g, 'View landed-cost calculations'),
            new PermissionDefinition(self::LANDED_CREATE, $g, 'Prepare landed-cost calculations'),
            new PermissionDefinition(self::LANDED_SUBMIT, $g, 'Submit landed-cost calculations for review'),
            new PermissionDefinition(self::LANDED_APPROVE, $g, 'Approve landed-cost calculations', 'Never the preparer or submitter.'),
            new PermissionDefinition(self::LANDED_POST, $g, 'Post landed cost to inventory valuation'),
            new PermissionDefinition(self::LANDED_REVERSE, $g, 'Reverse posted landed cost'),
            new PermissionDefinition(self::REPORTS_VIEW, $g, 'View import reports'),
            new PermissionDefinition(self::REPORTS_VIEW_FINANCIALS, $g, 'View financial import reports', 'Costs, landed cost and rate variances.'),
        ];
    }
}
