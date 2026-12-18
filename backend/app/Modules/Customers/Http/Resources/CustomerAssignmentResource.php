<?php

namespace App\Modules\Customers\Http\Resources;

use App\Modules\Customers\Models\CustomerRepresentativeAssignment;
use App\Modules\SalesRepresentatives\Models\SalesRepresentative;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin CustomerRepresentativeAssignment
 */
class CustomerAssignmentResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $rep = fn (?SalesRepresentative $rep): ?array => $rep === null ? null : [
            'id' => $rep->ulid,
            'code' => $rep->code,
            'name' => $rep->name,
        ];

        return [
            'id' => $this->ulid,
            /** @var array{id: string, code: string, name: string}|null */
            'from' => $rep($this->fromRepresentative),
            /** @var array{id: string, code: string, name: string}|null */
            'to' => $rep($this->toRepresentative),
            'reason' => $this->reason,
            /** @var array{id: string, name: string}|null */
            'assigned_by' => $this->assigner === null ? null : [
                'id' => $this->assigner->getAttribute('ulid'),
                'name' => $this->assigner->getAttribute('name'),
            ],
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
