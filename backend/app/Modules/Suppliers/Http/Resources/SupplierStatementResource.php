<?php

namespace App\Modules\Suppliers\Http\Resources;

use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @property-read array{available: bool, unavailable_reason: string|null, currency_code: string, from: string, to: string, opening_balance: array{amount: string, currency: string}|null, closing_balance: array{amount: string, currency: string}|null, lines: list<array{entry: mixed, running_balance: array{amount: string, currency: string}}>} $resource
 */
class SupplierStatementResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'available' => $this->resource['available'],
            'unavailable_reason' => $this->resource['unavailable_reason'],
            'currency_code' => $this->resource['currency_code'],
            'from' => $this->resource['from'],
            'to' => $this->resource['to'],
            /** @var array{amount: string, currency: string}|null */
            'opening_balance' => $this->resource['opening_balance'],
            /** @var array{amount: string, currency: string}|null */
            'closing_balance' => $this->resource['closing_balance'],
            /** @var list<array{entry: array<string, mixed>, running_balance: array{amount: string, currency: string}}> */
            'lines' => $this->resource['lines'],
        ];
    }
}
