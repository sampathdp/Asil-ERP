<?php

namespace App\Modules\Organization\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Organization\Data\BranchData;
use App\Modules\Organization\Enums\BranchType;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Organization;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Illuminate\Support\Facades\DB;

/**
 * Creates or updates a branch.
 *
 * Rules: one head office per organization; the head office cannot be
 * deactivated (every organization must keep one active branch of record).
 */
final class SaveBranch
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function create(Organization $organization, BranchData $data): Branch
    {
        return DB::transaction(function () use ($organization, $data): Branch {
            // Serialise branch changes per organization so the head-office rule
            // cannot be bypassed by two concurrent requests.
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();

            $this->guardHeadOffice($organization, $data->type, null);

            $branch = new Branch($data->toAttributes());
            $branch->organization()->associate($organization);
            $branch->save();

            $this->audit->record('branch.created', 'organization', $branch, [], $branch->only([
                'code', 'name', 'type', 'is_active',
            ]));

            return $branch;
        });
    }

    public function update(Branch $branch, BranchData $data): Branch
    {
        return DB::transaction(function () use ($branch, $data): Branch {
            Organization::query()->whereKey($branch->organization_id)->lockForUpdate()->first();

            if ($branch->type === BranchType::HeadOffice && ! $data->isActive) {
                throw new BusinessRuleViolation('The head office branch cannot be deactivated.', 'HEAD_OFFICE_REQUIRED');
            }

            $this->guardHeadOffice($branch->organization, $data->type, $branch->id);

            $branch->fill($data->toAttributes())->save();

            $event = $branch->wasChanged('is_active')
                ? ($branch->is_active ? 'branch.activated' : 'branch.deactivated')
                : 'branch.updated';
            $this->audit->recordUpdate($event, 'organization', $branch);

            return $branch;
        });
    }

    private function guardHeadOffice(Organization $organization, BranchType $type, ?int $ignoreBranchId): void
    {
        if ($type !== BranchType::HeadOffice) {
            return;
        }

        $exists = Branch::query()
            ->where('organization_id', $organization->id)
            ->where('type', BranchType::HeadOffice)
            ->when($ignoreBranchId !== null, fn ($query) => $query->whereKeyNot($ignoreBranchId))
            ->exists();

        if ($exists) {
            throw new BusinessRuleViolation(
                'This organization already has a head office branch.',
                'HEAD_OFFICE_EXISTS',
                ['type' => ['Only one head office branch is allowed.']],
            );
        }
    }
}
