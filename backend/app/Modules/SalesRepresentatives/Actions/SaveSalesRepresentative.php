<?php

namespace App\Modules\SalesRepresentatives\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Files\Enums\FileCategory;
use App\Modules\Files\Services\FileAttachments;
use App\Modules\Organization\Models\Organization;
use App\Modules\SalesRepresentatives\Data\SalesRepresentativeData;
use App\Modules\SalesRepresentatives\Models\SalesRepresentative;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Domain\Approval\ApprovalStatus;
use App\Modules\System\Enums\DocumentType;
use App\Modules\System\Services\DocumentNumberGenerator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Registers and edits sales representatives.
 *
 * - The code is allocated from the sales_rep_reference sequence inside the
 *   registration transaction (gap-free, never reused).
 * - New registrations wait for approval.
 * - A linked login account must be in the same organisation and can belong to
 *   one representative only.
 */
final class SaveSalesRepresentative
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly DocumentNumberGenerator $numbers,
        private readonly FileAttachments $files,
    ) {}

    public function create(OrganizationMember $actor, SalesRepresentativeData $data): SalesRepresentative
    {
        return DB::transaction(function () use ($actor, $data): SalesRepresentative {
            $organization = Organization::query()->findOrFail($actor->organizationId());

            $rep = new SalesRepresentative($data->profileAttributes());
            $rep->organization_id = $organization->id;
            $rep->user_id = $this->resolveUserId($actor, $data->userUlid, null);
            $rep->nic_document_file_id = $this->files->resolve(
                $data->nicDocumentUlid, FileCategory::IdentityDocument, $actor, 'nic_document_id'
            );
            $rep->status = ApprovalStatus::PendingApproval;
            $rep->created_by = (int) $actor->getAuthIdentifier();
            $rep->code = $this->numbers->next($organization, DocumentType::SalesRepReference);
            $rep->save();

            $this->audit->record('sales_rep.registered', 'sales_representatives', $rep, [], $rep->only([
                'code', 'name', 'nic_number', 'phone', 'email', 'address_line1', 'address_line2',
                'city', 'district', 'user_id', 'nic_document_file_id', 'status',
            ]));

            return $rep;
        });
    }

    public function update(OrganizationMember $actor, SalesRepresentative $rep, SalesRepresentativeData $data): SalesRepresentative
    {
        return DB::transaction(function () use ($actor, $rep, $data): SalesRepresentative {
            $rep = SalesRepresentative::query()->lockForUpdate()->findOrFail($rep->id);

            $rep->fill($data->profileAttributes());
            $rep->user_id = $this->resolveUserId($actor, $data->userUlid, $rep->id);
            $rep->nic_document_file_id = $this->files->resolve(
                $data->nicDocumentUlid, FileCategory::IdentityDocument, $actor, 'nic_document_id', $rep->nic_document_file_id
            );
            $rep->save();

            $this->audit->recordUpdate('sales_rep.updated', 'sales_representatives', $rep);

            return $rep;
        });
    }

    private function resolveUserId(OrganizationMember $actor, ?string $userUlid, ?int $ignoreRepId): ?int
    {
        if ($userUlid === null || $userUlid === '') {
            return null;
        }

        /** @var class-string<Model> $userModel */
        $userModel = config('auth.providers.users.model');
        $user = $userModel::query()
            ->where('ulid', $userUlid)
            ->where('organization_id', $actor->organizationId())
            ->first(['id']);

        if ($user === null) {
            throw ValidationException::withMessages(['user_id' => 'The selected user does not exist.']);
        }

        $userId = (int) $user->getKey();
        $alreadyLinked = SalesRepresentative::query()
            ->where('user_id', $userId)
            ->when($ignoreRepId !== null, fn ($query) => $query->whereKeyNot($ignoreRepId))
            ->exists();

        if ($alreadyLinked) {
            throw ValidationException::withMessages(['user_id' => 'This user is already linked to another sales representative.']);
        }

        return $userId;
    }
}
