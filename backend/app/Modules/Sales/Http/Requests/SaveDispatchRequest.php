<?php

namespace App\Modules\Sales\Http\Requests;

use App\Modules\Sales\Models\SalesDispatch;
use App\Modules\Sales\SalesPermissions as P;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class SaveDispatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        $dispatch = $this->route('sales_dispatch');
        if ($dispatch instanceof SalesDispatch) {
            Gate::authorize('update', $dispatch);
        } elseif (! $this->user()?->can(P::DISPATCHES_CREATE)) {
            throw new AuthorizationException;
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = ! $this->route('sales_dispatch') instanceof SalesDispatch;

        return [
            /** Public id of the approved order (create only). */
            'sales_order_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            'dispatch_date' => ['required', 'date_format:Y-m-d'],
            'transport_method' => ['nullable', 'string', 'max:100'],
            'vehicle_number' => ['nullable', 'string', 'max:50'],
            'driver_name' => ['nullable', 'string', 'max:150'],
            'delivery_address' => ['nullable', 'string', 'max:500'],
            'delivery_reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.order_line_id' => ['required', 'string', 'size:26'],
            'lines.*.quantity' => ['required', 'string', 'regex:'.Amounts::REGEX],
            /** Bin to take from; chosen automatically when omitted. */
            'lines.*.warehouse_location_id' => ['nullable', 'string', 'size:26'],
        ];
    }
}
