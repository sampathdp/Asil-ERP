<?php

namespace App\Modules\Sales;

use App\Modules\Shared\Authorization\PermissionDefinition;

final class SalesPermissions
{
    public const QUOTATIONS_VIEW = 'sales_quotations.view';

    public const QUOTATIONS_CREATE = 'sales_quotations.create';

    public const QUOTATIONS_UPDATE = 'sales_quotations.update';

    public const QUOTATIONS_SUBMIT = 'sales_quotations.submit';

    public const QUOTATIONS_APPROVE = 'sales_quotations.approve';

    public const QUOTATIONS_REJECT = 'sales_quotations.reject';

    public const QUOTATIONS_CANCEL = 'sales_quotations.cancel';

    public const QUOTATIONS_CONVERT = 'sales_quotations.convert';

    public const ORDERS_VIEW = 'sales_orders.view';

    /** Orders of customers assigned to other representatives. */
    public const ORDERS_VIEW_ALL = 'sales_orders.view_all';

    public const ORDERS_CREATE = 'sales_orders.create';

    public const ORDERS_UPDATE = 'sales_orders.update';

    public const ORDERS_SUBMIT = 'sales_orders.submit';

    public const ORDERS_APPROVE = 'sales_orders.approve';

    public const ORDERS_REJECT = 'sales_orders.reject';

    public const ORDERS_CANCEL = 'sales_orders.cancel';

    public const ORDERS_REVISE = 'sales_orders.revise';

    public const ORDERS_OVERRIDE_PRICE = 'sales_orders.override_price';

    public const ORDERS_OVERRIDE_CREDIT = 'sales_orders.override_credit';

    public const ORDERS_VIEW_PRICES = 'sales_orders.view_prices';

    public const ORDERS_VIEW_CREDIT = 'sales_orders.view_credit';

    public const RESERVATIONS_VIEW = 'sales_reservations.view';

    public const RESERVATIONS_RESERVE = 'sales_reservations.reserve';

    public const RESERVATIONS_RELEASE = 'sales_reservations.release';

    public const PICKING_VIEW = 'sales_picking.view';

    public const PICKING_CREATE = 'sales_picking.create';

    public const PICKING_CONFIRM = 'sales_picking.confirm';

    public const DISPATCHES_VIEW = 'sales_dispatches.view';

    public const DISPATCHES_CREATE = 'sales_dispatches.create';

    public const DISPATCHES_POST = 'sales_dispatches.post';

    public const DISPATCHES_REVERSE = 'sales_dispatches.reverse';

    public const INVOICES_VIEW = 'sales_invoices.view';

    public const INVOICES_CREATE = 'sales_invoices.create';

    public const INVOICES_ISSUE = 'sales_invoices.issue';

    public const INVOICES_CANCEL = 'sales_invoices.cancel';

    public const REPORTS_VIEW = 'sales_reports.view';

    public const REPORTS_VIEW_FINANCIALS = 'sales_reports.view_financials';

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        $g = 'sales';

        return [
            new PermissionDefinition(self::QUOTATIONS_VIEW, $g, 'View sales quotations'),
            new PermissionDefinition(self::QUOTATIONS_CREATE, $g, 'Create sales quotations'),
            new PermissionDefinition(self::QUOTATIONS_UPDATE, $g, 'Edit draft quotations and create revisions'),
            new PermissionDefinition(self::QUOTATIONS_SUBMIT, $g, 'Submit quotations for approval'),
            new PermissionDefinition(self::QUOTATIONS_APPROVE, $g, 'Approve quotations', 'Never one\'s own quotation.'),
            new PermissionDefinition(self::QUOTATIONS_REJECT, $g, 'Reject quotations', 'Reason required.'),
            new PermissionDefinition(self::QUOTATIONS_CANCEL, $g, 'Cancel quotations'),
            new PermissionDefinition(self::QUOTATIONS_CONVERT, $g, 'Convert accepted quotations to sales orders'),
            new PermissionDefinition(self::ORDERS_VIEW, $g, 'View sales orders', 'Only orders of one\'s own customers unless view_all is also held.'),
            new PermissionDefinition(self::ORDERS_VIEW_ALL, $g, 'View sales orders of all representatives'),
            new PermissionDefinition(self::ORDERS_CREATE, $g, 'Create sales orders'),
            new PermissionDefinition(self::ORDERS_UPDATE, $g, 'Edit draft sales orders'),
            new PermissionDefinition(self::ORDERS_SUBMIT, $g, 'Submit sales orders for approval'),
            new PermissionDefinition(self::ORDERS_APPROVE, $g, 'Approve sales orders', 'Never one\'s own order.'),
            new PermissionDefinition(self::ORDERS_REJECT, $g, 'Reject sales orders', 'Reason required.'),
            new PermissionDefinition(self::ORDERS_CANCEL, $g, 'Cancel sales orders', 'Releases reservations.'),
            new PermissionDefinition(self::ORDERS_REVISE, $g, 'Revise approved sales orders'),
            new PermissionDefinition(self::ORDERS_OVERRIDE_PRICE, $g, 'Override the list price on an order line', 'Reason required; recorded.'),
            new PermissionDefinition(self::ORDERS_OVERRIDE_CREDIT, $g, 'Override a credit-limit refusal', 'Reason required; recorded.'),
            new PermissionDefinition(self::ORDERS_VIEW_PRICES, $g, 'View prices and totals on sales documents', 'Without it, documents show quantities only.'),
            new PermissionDefinition(self::ORDERS_VIEW_CREDIT, $g, 'View customer credit position'),
            new PermissionDefinition(self::RESERVATIONS_VIEW, $g, 'View stock reservations and availability'),
            new PermissionDefinition(self::RESERVATIONS_RESERVE, $g, 'Reserve stock for sales orders'),
            new PermissionDefinition(self::RESERVATIONS_RELEASE, $g, 'Release stock reservations'),
            new PermissionDefinition(self::PICKING_VIEW, $g, 'View picking lists'),
            new PermissionDefinition(self::PICKING_CREATE, $g, 'Create picking lists'),
            new PermissionDefinition(self::PICKING_CONFIRM, $g, 'Confirm picked quantities'),
            new PermissionDefinition(self::DISPATCHES_VIEW, $g, 'View dispatches'),
            new PermissionDefinition(self::DISPATCHES_CREATE, $g, 'Create dispatches'),
            new PermissionDefinition(self::DISPATCHES_POST, $g, 'Post dispatches to stock'),
            new PermissionDefinition(self::DISPATCHES_REVERSE, $g, 'Reverse posted dispatches'),
            new PermissionDefinition(self::INVOICES_VIEW, $g, 'View sales invoices'),
            new PermissionDefinition(self::INVOICES_CREATE, $g, 'Create sales invoices from dispatches'),
            new PermissionDefinition(self::INVOICES_ISSUE, $g, 'Issue sales invoices'),
            new PermissionDefinition(self::INVOICES_CANCEL, $g, 'Cancel sales invoices'),
            new PermissionDefinition(self::REPORTS_VIEW, $g, 'View sales reports'),
            new PermissionDefinition(self::REPORTS_VIEW_FINANCIALS, $g, 'View financial values in sales reports'),
        ];
    }
}
