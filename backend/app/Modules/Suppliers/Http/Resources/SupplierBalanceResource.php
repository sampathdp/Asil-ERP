<?php

namespace App\Modules\Suppliers\Http\Resources;

use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * Balance view of a supplier account. When `available` is false nothing has
 * been posted and nothing can be posted yet (Stage 2.3 enables it), so the
 * amounts are null rather than a misleading zero.
 *
 * @property-read array{available: bool, currency_code: string, unavailable_reason: string|null, balance: array{amount: string, currency: string}|null, outstanding_payable: array{amount: string, currency: string}|null, credit_limit: array{amount: string, currency: string}|null, outstanding_invoices: array{available: bool, items: list<mixed>, unavailable_reason: string|null}} $resource
 */
class SupplierBalanceResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** False until purchasing can post to the account. */
            'available' => $this->resource['available'],
            'currency_code' => $this->resource['currency_code'],
            'unavailable_reason' => $this->resource['unavailable_reason'],
            /** @var array{amount: string, currency: string}|null Net owed to the supplier (negative = they owe us). */
            'balance' => $this->resource['balance'],
            /** @var array{amount: string, currency: string}|null */
            'outstanding_payable' => $this->resource['outstanding_payable'],
            /** @var array{amount: string, currency: string}|null Present only with suppliers.view_terms. */
            'credit_limit' => $this->resource['credit_limit'],
            /** @var array{available: bool, items: list<mixed>, unavailable_reason: string|null} */
            'outstanding_invoices' => $this->resource['outstanding_invoices'],
        ];
    }
}
