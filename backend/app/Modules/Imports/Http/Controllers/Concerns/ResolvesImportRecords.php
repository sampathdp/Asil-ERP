<?php

namespace App\Modules\Imports\Http\Controllers\Concerns;

use App\Modules\Imports\Models\ImportCostCategory;
use App\Modules\Inventory\Http\Controllers\ResolvesInventoryRecords;
use App\Modules\Purchasing\Models\GoodsReceivedNote;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\SupplierInvoice;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Looks up the records a request names by public id, inside the caller's
 * organisation only: another organisation's record is "does not exist".
 */
trait ResolvesImportRecords
{
    use ResolvesInventoryRecords;

    protected function actor(Request $request): OrganizationMember
    {
        /** @var OrganizationMember $user */
        $user = $request->user();

        return $user;
    }

    protected function supplierOf(OrganizationMember $user, ?string $ulid, string $field): ?Supplier
    {
        if ($ulid === null || $ulid === '') {
            return null;
        }

        return Supplier::query()->where('organization_id', $user->organizationId())->where('ulid', $ulid)->first()
            ?? throw ValidationException::withMessages([$field => 'The selected supplier does not exist.']);
    }

    protected function orderOf(OrganizationMember $user, string $ulid, string $field = 'purchase_order_id'): PurchaseOrder
    {
        return PurchaseOrder::query()->where('organization_id', $user->organizationId())->where('ulid', $ulid)->first()
            ?? throw ValidationException::withMessages([$field => 'The selected purchase order does not exist.']);
    }

    protected function invoiceOf(OrganizationMember $user, ?string $ulid, string $field = 'supplier_invoice_id'): ?SupplierInvoice
    {
        if ($ulid === null || $ulid === '') {
            return null;
        }

        return SupplierInvoice::query()->where('organization_id', $user->organizationId())->where('ulid', $ulid)->first()
            ?? throw ValidationException::withMessages([$field => 'The selected invoice does not exist.']);
    }

    protected function receiptOf(OrganizationMember $user, string $ulid, string $field = 'goods_received_note_id'): GoodsReceivedNote
    {
        return GoodsReceivedNote::query()->where('organization_id', $user->organizationId())->where('ulid', $ulid)->first()
            ?? throw ValidationException::withMessages([$field => 'The selected receipt does not exist.']);
    }

    protected function categoryOf(OrganizationMember $user, string $ulid, string $field = 'category_id'): ImportCostCategory
    {
        return ImportCostCategory::query()->where('organization_id', $user->organizationId())->where('ulid', $ulid)->first()
            ?? throw ValidationException::withMessages([$field => 'The selected category does not exist.']);
    }
}
