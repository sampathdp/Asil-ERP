<?php

namespace App\Modules\Inventory;

use App\Modules\Shared\Authorization\PermissionDefinition;

final class InventoryPermissions
{
    public const VIEW = 'inventory.view';

    public const VIEW_LEDGER = 'inventory.view_ledger';

    public const VIEW_COSTS = 'inventory.view_costs';

    public const VIEW_REPORTS = 'inventory.view_reports';

    public const REVERSE = 'inventory.reverse';

    public const POST_OPENING_STOCK = 'opening_stock.post';

    public const ADJUSTMENTS_VIEW = 'stock_adjustments.view';

    public const ADJUSTMENTS_CREATE = 'stock_adjustments.create';

    public const ADJUSTMENTS_APPROVE = 'stock_adjustments.approve';

    public const TRANSFERS_VIEW = 'stock_transfers.view';

    public const TRANSFERS_CREATE = 'stock_transfers.create';

    public const TRANSFERS_APPROVE = 'stock_transfers.approve';

    public const TRANSFERS_DISPATCH = 'stock_transfers.dispatch';

    public const TRANSFERS_RECEIVE = 'stock_transfers.receive';

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        return [
            new PermissionDefinition(self::VIEW, 'inventory', 'View stock balances', 'Quantities on hand per product, warehouse and location.'),
            new PermissionDefinition(self::VIEW_LEDGER, 'inventory', 'View the stock ledger', 'Every posted stock movement and posting.'),
            new PermissionDefinition(self::VIEW_COSTS, 'inventory', 'View stock costs and values', 'Unit costs, average costs and inventory value. Without it, only quantities are shown.'),
            new PermissionDefinition(self::VIEW_REPORTS, 'inventory', 'View inventory reports'),
            new PermissionDefinition(self::REVERSE, 'inventory', 'Reverse stock postings', 'Reverse posted opening stock and stock adjustments (reason required).'),
            new PermissionDefinition(self::POST_OPENING_STOCK, 'inventory', 'Post opening stock', 'Post a submitted opening stock batch to the stock ledger.'),
            new PermissionDefinition(self::ADJUSTMENTS_VIEW, 'inventory', 'View stock adjustments'),
            new PermissionDefinition(self::ADJUSTMENTS_CREATE, 'inventory', 'Prepare stock adjustments', 'Create, edit, submit and cancel adjustments.'),
            new PermissionDefinition(self::ADJUSTMENTS_APPROVE, 'inventory', 'Approve stock adjustments', 'Approve (posts the stock change) or reject. Never one\'s own adjustment.'),
            new PermissionDefinition(self::TRANSFERS_VIEW, 'inventory', 'View warehouse transfers'),
            new PermissionDefinition(self::TRANSFERS_CREATE, 'inventory', 'Prepare warehouse transfers', 'Create, edit, submit and cancel transfers.'),
            new PermissionDefinition(self::TRANSFERS_APPROVE, 'inventory', 'Approve warehouse transfers', 'Approve or reject transfers; close a transfer short.'),
            new PermissionDefinition(self::TRANSFERS_DISPATCH, 'inventory', 'Dispatch warehouse transfers', 'Send approved transfers from the source warehouse.'),
            new PermissionDefinition(self::TRANSFERS_RECEIVE, 'inventory', 'Receive warehouse transfers', 'Confirm receipt at the destination warehouse.'),
        ];
    }
}
