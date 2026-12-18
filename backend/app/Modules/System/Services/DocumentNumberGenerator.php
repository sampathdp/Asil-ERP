<?php

namespace App\Modules\System\Services;

use App\Modules\Organization\Models\Organization;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\System\Enums\DocumentType;
use App\Modules\System\Models\DocumentSequence;
use App\Modules\System\Models\DocumentSequenceCounter;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Concurrency-safe, gap-free document numbers.
 *
 * Must be called inside the database transaction that saves the document:
 *
 *   DB::transaction(function () use ($generator, $org) {
 *       $invoice->number = $generator->next($org, DocumentType::Invoice);
 *       $invoice->save();
 *   });
 *
 * How it stays correct under concurrency:
 *  1. The sequence row is locked FOR UPDATE, serialising all allocations of
 *     that series (and avoiding the shared-lock deadlock of INSERT IGNORE +
 *     SELECT FOR UPDATE on a fresh counter row).
 *  2. The period counter row is created if missing and incremented while the
 *     lock is held.
 *  3. The number is committed together with the document. If the document's
 *     transaction rolls back, so does the increment - no gaps, no duplicates.
 *
 * MAX(number)+1 is never used.
 */
final class DocumentNumberGenerator
{
    public function next(Organization $organization, DocumentType $type, ?CarbonInterface $businessDate = null): string
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Document numbers must be generated inside the transaction that saves the document.');
        }

        /** @var DocumentSequence|null $sequence */
        $sequence = DocumentSequence::query()
            ->where('organization_id', $organization->id)
            ->where('document_type', $type)
            ->lockForUpdate()
            ->first();

        if ($sequence === null || ! $sequence->is_active) {
            throw new BusinessRuleViolation("Document numbering is not configured for {$type->label()}.", 'SEQUENCE_NOT_CONFIGURED');
        }

        $date = Carbon::instance($businessDate ?? now())->setTimezone($organization->timezone);
        $periodKey = $sequence->reset_period->periodKey($date);

        $counter = DocumentSequenceCounter::query()
            ->where('document_sequence_id', $sequence->id)
            ->where('period_key', $periodKey)
            ->lockForUpdate()
            ->first();

        if ($counter === null) {
            $counter = new DocumentSequenceCounter([
                'document_sequence_id' => $sequence->id,
                'period_key' => $periodKey,
                'last_number' => 0,
            ]);
        }

        $counter->last_number++;
        $counter->save();

        return $this->format($sequence, $counter->last_number, $date);
    }

    /**
     * Preview of the next number without allocating it (for settings screens).
     */
    public function preview(DocumentSequence $sequence, ?CarbonInterface $businessDate = null): string
    {
        $date = Carbon::instance($businessDate ?? now())->setTimezone($sequence->organization->timezone);
        $last = (int) DocumentSequenceCounter::query()
            ->where('document_sequence_id', $sequence->id)
            ->where('period_key', $sequence->reset_period->periodKey($date))
            ->value('last_number');

        return $this->format($sequence, $last + 1, $date);
    }

    public function format(DocumentSequence $sequence, int $number, CarbonInterface $date): string
    {
        return strtr($sequence->format, [
            '{PREFIX}' => $sequence->prefix,
            '{YYYY}' => $date->format('Y'),
            '{YY}' => $date->format('y'),
            '{MM}' => $date->format('m'),
            '{SEQ}' => str_pad((string) $number, $sequence->padding, '0', STR_PAD_LEFT),
        ]);
    }
}
