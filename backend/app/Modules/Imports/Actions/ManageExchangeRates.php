<?php

namespace App\Modules\Imports\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Imports\Enums\RateStatus;
use App\Modules\Imports\Enums\RateType;
use App\Modules\Imports\Models\ImportExchangeRate;
use App\Modules\Organization\Models\Organization;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Exchange rates are an append-only history. A new rate is recorded, approved
 * by a different user and only then usable; nothing ever edits a rate, and
 * snapshots copied from it onto shipments and charges keep their own value.
 */
final class ManageExchangeRates
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(OrganizationMember $actor, array $data): ImportExchangeRate
    {
        $organization = Organization::query()->findOrFail($actor->organizationId());
        $currency = strtoupper((string) $data['currency_code']);
        if ($currency === $organization->base_currency) {
            throw ValidationException::withMessages(['currency_code' => "The rate is quoted against the base currency {$organization->base_currency}; choose a foreign currency."]);
        }
        $rate = BigDecimal::of((string) $data['rate']);
        if (! $rate->isPositive() || $rate->getScale() > 8) {
            throw ValidationException::withMessages(['rate' => 'Enter a rate greater than zero with at most 8 decimals.']);
        }

        return DB::transaction(function () use ($actor, $organization, $currency, $rate, $data): ImportExchangeRate {
            $record = new ImportExchangeRate([
                'currency_code' => $currency,
                'base_currency_code' => $organization->base_currency,
                'rate' => (string) $rate->toScale(8),
                'effective_date' => $data['effective_date'],
                'rate_type' => RateType::from((string) $data['rate_type']),
                'source' => $data['source'],
                'reference' => $data['reference'] ?? null,
                'status' => RateStatus::PendingApproval,
            ]);
            $record->organization_id = $organization->id;
            $record->created_by = (int) $actor->getAuthIdentifier();
            $record->save();

            $this->audit->record('import_exchange_rate.created', 'imports', $record, [], $this->snapshot($record));

            return $record;
        });
    }

    public function approve(OrganizationMember $actor, ImportExchangeRate $rate): ImportExchangeRate
    {
        return DB::transaction(function () use ($actor, $rate): ImportExchangeRate {
            $rate = ImportExchangeRate::query()->lockForUpdate()->findOrFail($rate->id);
            $rate->status->assertCanTransitionTo(RateStatus::Approved);
            $actorId = (int) $actor->getAuthIdentifier();
            if ($rate->created_by === $actorId) {
                throw new BusinessRuleViolation('An exchange rate must be approved by someone other than the person who recorded it.', 'SELF_APPROVAL', [], 403);
            }
            $rate->status = RateStatus::Approved;
            $rate->approved_by = $actorId;
            $rate->approved_at = now();
            $rate->save();
            $this->audit->recordUpdate('import_exchange_rate.approved', 'imports', $rate);

            return $rate;
        });
    }

    public function reject(OrganizationMember $actor, ImportExchangeRate $rate, string $reason): ImportExchangeRate
    {
        return DB::transaction(function () use ($actor, $rate, $reason): ImportExchangeRate {
            $rate = ImportExchangeRate::query()->lockForUpdate()->findOrFail($rate->id);
            $rate->status->assertCanTransitionTo(RateStatus::Rejected);
            $rate->status = RateStatus::Rejected;
            $rate->status_reason = $reason;
            $rate->approved_by = (int) $actor->getAuthIdentifier();
            $rate->approved_at = now();
            $rate->save();
            $this->audit->recordUpdate('import_exchange_rate.rejected', 'imports', $rate, ['reason' => $reason]);

            return $rate;
        });
    }

    /**
     * The approved rate named by a public id, checked for organisation,
     * currency, base currency and purpose. This is the only way a snapshot
     * is taken, so a pending, rejected or mismatched rate is never used.
     *
     * @param  list<RateType>  $allowedTypes
     */
    public function requireApproved(int $organizationId, ?string $ulid, string $currencyCode, array $allowedTypes, string $field): ImportExchangeRate
    {
        $rate = $ulid === null || $ulid === '' ? null : ImportExchangeRate::query()
            ->where('organization_id', $organizationId)
            ->where('ulid', $ulid)
            ->first();
        $baseCurrency = (string) Organization::query()->whereKey($organizationId)->value('base_currency');

        if ($rate === null) {
            throw ValidationException::withMessages([$field => "Choose an approved {$currencyCode} exchange rate."]);
        }
        if ($rate->status !== RateStatus::Approved) {
            throw ValidationException::withMessages([$field => 'The selected exchange rate is not approved.']);
        }
        if ($rate->currency_code !== $currencyCode || $rate->base_currency_code !== $baseCurrency) {
            throw ValidationException::withMessages([$field => "The selected rate is for {$rate->currency_code}/{$rate->base_currency_code}, not {$currencyCode}/{$baseCurrency}."]);
        }
        if (! in_array($rate->rate_type, $allowedTypes, true)) {
            $names = implode(' or ', array_map(fn (RateType $t) => $t->label(), $allowedTypes));
            throw ValidationException::withMessages([$field => "Use a rate recorded for: {$names}."]);
        }

        return $rate;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(ImportExchangeRate $rate): array
    {
        return [
            'currency_code' => $rate->currency_code,
            'base_currency_code' => $rate->base_currency_code,
            'rate' => $rate->rate,
            'effective_date' => $rate->effective_date->toDateString(),
            'rate_type' => $rate->rate_type->value,
            'source' => $rate->source,
            'reference' => $rate->reference,
        ];
    }
}
