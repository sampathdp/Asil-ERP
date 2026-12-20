<?php

namespace App\Modules\Imports\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Imports\Actions\ManageExchangeRates;
use App\Modules\Imports\Enums\RateStatus;
use App\Modules\Imports\Enums\RateType;
use App\Modules\Imports\Http\Controllers\Concerns\ResolvesImportRecords;
use App\Modules\Imports\Http\Resources\ExchangeRateResource;
use App\Modules\Imports\Models\ImportExchangeRate;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ExchangeRateController extends Controller
{
    use ResolvesImportRecords;

    /**
     * Exchange-rate history (append-only).
     *
     * Filters: currency_code, rate_type, status, date_from, date_to. Sort: effective_date, created_at.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', ImportExchangeRate::class);
        $user = $this->actor($request);

        $rates = ListQuery::for(
            ImportExchangeRate::query()->where('organization_id', $user->organizationId())->with(['creator:id,ulid,name', 'approver:id,ulid,name']),
            $request,
        )
            ->searchable(['source', 'reference', 'currency_code'])
            ->filters([
                'currency_code' => fn (Builder $q, string $v) => $q->where('currency_code', strtoupper($v)),
                'rate_type' => function (Builder $q, string $v): void {
                    $this->assertEnum(RateType::class, $v, 'filter');
                    $q->where('rate_type', $v);
                },
                'status' => function (Builder $q, string $v): void {
                    $this->assertEnum(RateStatus::class, $v, 'filter');
                    $q->where('status', $v);
                },
                'date_from' => fn (Builder $q, string $v) => $q->where('effective_date', '>=', $this->date($v)),
                'date_to' => fn (Builder $q, string $v) => $q->where('effective_date', '<=', $this->date($v)),
            ])
            ->sorts(['effective_date' => 'effective_date', 'created_at' => 'created_at'], ['-effective_date', '-id'])
            ->paginate();

        return ExchangeRateResource::collection($rates);
    }

    public function store(Request $request, ManageExchangeRates $action): ExchangeRateResource
    {
        Gate::authorize('create', ImportExchangeRate::class);
        $data = $request->validate([
            'currency_code' => ['required', 'string', 'size:3', 'alpha'],
            'rate' => ['required', 'string', 'regex:/^\d{1,11}(\.\d{1,8})?$/'],
            'effective_date' => ['required', 'date_format:Y-m-d'],
            'rate_type' => ['required', Rule::enum(RateType::class)],
            'source' => ['required', 'string', 'max:100'],
            'reference' => ['nullable', 'string', 'max:150'],
        ]);

        return ExchangeRateResource::make($action->create($this->actor($request), $data)->load(['creator:id,ulid,name']))->withMessage('Exchange rate recorded; it needs approval before use.');
    }

    public function approve(Request $request, ImportExchangeRate $rate, ManageExchangeRates $action): ExchangeRateResource
    {
        Gate::authorize('approve', $rate);

        return ExchangeRateResource::make($action->approve($this->actor($request), $rate)->load(['creator:id,ulid,name', 'approver:id,ulid,name']))->withMessage('Exchange rate approved.');
    }

    public function reject(ReasonRequest $request, ImportExchangeRate $rate, ManageExchangeRates $action): ExchangeRateResource
    {
        Gate::authorize('approve', $rate);

        return ExchangeRateResource::make($action->reject($this->actor($request), $rate, $request->reason())->load(['creator:id,ulid,name', 'approver:id,ulid,name']))->withMessage('Exchange rate rejected.');
    }
}
