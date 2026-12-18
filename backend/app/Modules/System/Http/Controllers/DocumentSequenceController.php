<?php

namespace App\Modules\System\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\System\Enums\SequenceResetPeriod;
use App\Modules\System\Http\Resources\DocumentSequenceResource;
use App\Modules\System\Models\DocumentSequence;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Document numbering configuration (settings.view / settings.update).
 */
class DocumentSequenceController extends Controller
{
    /**
     * List numbering series with a preview of the next number.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        /** @var OrganizationMember $user */
        $user = $request->user();

        $sequences = DocumentSequence::query()
            ->with('organization')
            ->where('organization_id', $user->organizationId())
            ->orderBy('name')
            ->get();

        return DocumentSequenceResource::collection($sequences);
    }

    /**
     * Change prefix / format / padding / reset period of a series. Existing
     * numbers are not affected; counters are never edited through the API.
     */
    public function update(Request $request, DocumentSequence $documentSequence, AuditLogger $audit): DocumentSequenceResource
    {
        /** @var OrganizationMember $user */
        $user = $request->user();
        abort_unless($documentSequence->organization_id === $user->organizationId(), 404);

        $validated = $request->validate([
            'prefix' => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9\-\/]*$/'],
            'format' => ['required', 'string', 'max:100', 'regex:/\{SEQ\}/', 'regex:/^[A-Za-z0-9\-\/_{}]+$/'],
            'padding' => ['required', 'integer', 'min:1', 'max:12'],
            'reset_period' => ['required', Rule::enum(SequenceResetPeriod::class)],
        ], [
            'format.regex' => 'The format must contain {SEQ} and only letters, digits, - / _ and tokens ({PREFIX} {YYYY} {YY} {MM} {SEQ}).',
        ]);

        DB::transaction(function () use ($documentSequence, $validated, $audit): void {
            DocumentSequence::query()->whereKey($documentSequence->id)->lockForUpdate()->first();
            $documentSequence->fill($validated)->save();
            $audit->recordUpdate('document_sequence.updated', 'system', $documentSequence);
        });

        return DocumentSequenceResource::make($documentSequence->load('organization'))->withMessage('Numbering updated.');
    }
}
