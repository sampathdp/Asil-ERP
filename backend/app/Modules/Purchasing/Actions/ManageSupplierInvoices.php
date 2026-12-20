<?php

namespace App\Modules\Purchasing\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Products\Models\Product;
use App\Modules\Purchasing\Enums\DocumentKind;
use App\Modules\Purchasing\Enums\GoodsReceiptStatus;
use App\Modules\Purchasing\Enums\MatchStatus;
use App\Modules\Purchasing\Enums\PurchaseOrderStatus;
use App\Modules\Purchasing\Enums\SupplierInvoiceStatus;
use App\Modules\Purchasing\Models\GoodsReceivedNote;
use App\Modules\Purchasing\Models\GoodsReceivedNoteLine;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\PurchaseOrderLine;
use App\Modules\Purchasing\Models\SupplierInvoice;
use App\Modules\Purchasing\Models\SupplierInvoiceLine;
use App\Modules\Purchasing\Services\PurchasingNumbers;
use App\Modules\Purchasing\Services\StatusHistory;
use App\Modules\Purchasing\Services\ThreeWayMatcher;
use App\Modules\Purchasing\Support\PurchaseAmounts;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Shared\Support\Amounts;
use App\Modules\Suppliers\Enums\LedgerEntryType;
use App\Modules\Suppliers\Enums\PaymentTermsType;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Models\SupplierAccount;
use App\Modules\Suppliers\Models\SupplierLedgerEntry;
use App\Modules\Suppliers\Models\SupplierTerms;
use App\Modules\Suppliers\Services\SupplierDirectory;
use App\Modules\Suppliers\Services\SupplierLedger;
use App\Modules\Suppliers\Services\SupplierTermsResolver;
use App\Modules\System\Enums\DocumentType;
use Brick\Math\BigDecimal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Supplier invoices: a financial document, separate from orders and receipts.
 *
 * draft -> pending approval (three-way match runs) -> approved -> posted (the
 * supplier ledger gets a purchase_invoice credit) -> partially / fully paid.
 *
 * Rules: supplier active for a new invoice; duplicate supplier invoice
 * numbers are refused (database unique key over active invoices, so concurrent
 * requests cannot both win); terms id and currency are snapshotted; computed
 * totals must equal the declared total; an invoice with match variances needs
 * an explicit exception approval (reason required) before it can post;
 * approver differs from creator and submitter; posting happens once and
 * only through SupplierLedger::post().
 */
final class ManageSupplierInvoices
{
    public function __construct(
        private readonly SupplierDirectory $suppliers,
        private readonly SupplierTermsResolver $terms,
        private readonly PurchasingNumbers $numbers,
        private readonly StatusHistory $history,
        private readonly ThreeWayMatcher $matcher,
        private readonly SupplierLedger $ledger,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(OrganizationMember $actor, array $data): SupplierInvoice
    {
        $organizationId = $actor->organizationId();
        $this->numbers->ensureSeries($organizationId, DocumentType::SupplierInvoice);

        try {
            return DB::transaction(function () use ($actor, $data, $organizationId): SupplierInvoice {
                $supplier = $this->suppliers->findUsable($organizationId, (string) $data['supplier_id']);
                $invoice = new SupplierInvoice;
                $invoice->organization_id = $organizationId;
                $invoice->internal_reference = $this->numbers->next($organizationId, DocumentType::SupplierInvoice);
                $invoice->status = SupplierInvoiceStatus::Draft;
                $invoice->match_status = MatchStatus::PendingMatching;
                $invoice->created_by = (int) $actor->getAuthIdentifier();
                $invoice->amount_settled = '0.0000';
                $this->fill($invoice, $supplier, $data);
                $invoice->save();
                $this->replaceLines($invoice, $data);

                $this->history->record(DocumentKind::SupplierInvoice, $invoice, 'created', null, $invoice->status->value, null, $invoice->created_by);
                $this->audit->record('supplier_invoice.created', 'purchasing', $invoice, [], $this->snapshot($invoice));

                return $invoice;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicate((string) $data['invoice_number']);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(OrganizationMember $actor, SupplierInvoice $invoice, array $data): SupplierInvoice
    {
        try {
            return DB::transaction(function () use ($actor, $invoice, $data): SupplierInvoice {
                $invoice = $this->lock($invoice);
                if (! $invoice->status->isEditable()) {
                    throw new BusinessRuleViolation('Only draft or rejected invoices can be edited.', 'INVOICE_LOCKED', status: 409);
                }
                $before = $this->snapshot($invoice);
                $supplier = $this->suppliers->findUsable($invoice->organization_id, (string) $data['supplier_id']);
                $this->fill($invoice, $supplier, $data);
                $invoice->match_status = MatchStatus::PendingMatching;
                $invoice->exception_reason = null;
                $invoice->save();
                $this->replaceLines($invoice, $data);
                $invoice->refresh();

                $this->audit->record('supplier_invoice.updated', 'purchasing', $invoice, $before, $this->snapshot($invoice), [], (int) $actor->getAuthIdentifier());

                return $invoice;
            });
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicate((string) $data['invoice_number']);
        }
    }

    public function submit(OrganizationMember $actor, SupplierInvoice $invoice): SupplierInvoice
    {
        return DB::transaction(function () use ($actor, $invoice): SupplierInvoice {
            $invoice = $this->lock($invoice);
            $invoice->status->assertCanTransitionTo(SupplierInvoiceStatus::PendingApproval);
            $this->suppliers->usable(Supplier::query()->findOrFail($invoice->supplier_id));

            $from = $invoice->status->value;
            $invoice->match_status = MatchStatus::PendingMatching;
            $invoice->exception_reason = null;
            $status = $this->matcher->run($invoice);
            $invoice->status = SupplierInvoiceStatus::PendingApproval;
            $invoice->status_reason = null;
            $invoice->submitted_by = (int) $actor->getAuthIdentifier();
            $invoice->submitted_at = now();
            $invoice->save();

            $this->history->record(DocumentKind::SupplierInvoice, $invoice, $from === 'rejected' ? 'resubmitted' : 'submitted', $from, $invoice->status->value, null, $invoice->submitted_by);
            $this->audit->recordUpdate('supplier_invoice.submitted', 'purchasing', $invoice, ['match_status' => $status->value]);

            return $invoice;
        });
    }

    /** Re-runs the match for an invoice that has not posted yet. */
    public function rematch(OrganizationMember $actor, SupplierInvoice $invoice): SupplierInvoice
    {
        return DB::transaction(function () use ($invoice): SupplierInvoice {
            $invoice = $this->lock($invoice);
            if ($invoice->status->isPosted() || in_array($invoice->status, [SupplierInvoiceStatus::Cancelled, SupplierInvoiceStatus::Reversed], true)) {
                throw new BusinessRuleViolation('A posted or closed invoice cannot be matched again.', 'INVOICE_LOCKED', status: 409);
            }
            $this->matcher->run($invoice);

            return $invoice;
        });
    }

    /**
     * Approves the invoice. With match variances the approver must give an
     * exception reason, which makes the match status "approved with exception".
     */
    public function approve(OrganizationMember $actor, SupplierInvoice $invoice, ?string $exceptionReason): SupplierInvoice
    {
        return DB::transaction(function () use ($actor, $invoice, $exceptionReason): SupplierInvoice {
            $invoice = $this->lock($invoice);
            $invoice->status->assertCanTransitionTo(SupplierInvoiceStatus::Approved);
            $actorId = (int) $actor->getAuthIdentifier();
            if ($invoice->created_by === $actorId || $invoice->submitted_by === $actorId) {
                throw new BusinessRuleViolation('An invoice must be approved by someone other than the person who created or submitted it.', 'SELF_APPROVAL', [], 403);
            }

            // Approve against the current facts, not those at submission.
            $this->matcher->run($invoice);
            if ($invoice->match_status === MatchStatus::Disputed) {
                throw new BusinessRuleViolation('The invoice is disputed; resolve or reject it.', 'INVOICE_DISPUTED');
            }
            if ($invoice->match_status === MatchStatus::MatchedWithVariance) {
                if (trim((string) $exceptionReason) === '') {
                    throw new BusinessRuleViolation('The invoice has unresolved matching variances. Approve it with an exception reason or reject it.', 'MATCH_EXCEPTION_REQUIRED', [
                        'exception_reason' => ['Explain why the variances are acceptable.'],
                    ]);
                }
                $invoice->match_status = MatchStatus::ApprovedWithException;
                $invoice->exception_reason = trim((string) $exceptionReason);
            }

            $invoice->status = SupplierInvoiceStatus::Approved;
            $invoice->approved_by = $actorId;
            $invoice->approved_at = now();
            $invoice->save();

            $this->history->record(DocumentKind::SupplierInvoice, $invoice, 'approved', SupplierInvoiceStatus::PendingApproval->value, $invoice->status->value, $invoice->exception_reason, $actorId);
            $this->audit->recordUpdate('supplier_invoice.approved', 'purchasing', $invoice, ['match_status' => $invoice->match_status->value, 'exception_reason' => $invoice->exception_reason]);

            return $invoice;
        });
    }

    public function reject(OrganizationMember $actor, SupplierInvoice $invoice, string $reason): SupplierInvoice
    {
        return DB::transaction(function () use ($actor, $invoice, $reason): SupplierInvoice {
            $invoice = $this->lock($invoice);
            $invoice->status->assertCanTransitionTo(SupplierInvoiceStatus::Rejected);
            $invoice->status = SupplierInvoiceStatus::Rejected;
            $invoice->status_reason = $reason;
            $invoice->save();

            $this->history->record(DocumentKind::SupplierInvoice, $invoice, 'rejected', SupplierInvoiceStatus::PendingApproval->value, $invoice->status->value, $reason, (int) $actor->getAuthIdentifier());
            $this->audit->recordUpdate('supplier_invoice.rejected', 'purchasing', $invoice, ['reason' => $reason]);

            return $invoice;
        });
    }

    /** Flags a pending invoice as disputed with the supplier; it cannot be approved until rejected and corrected. */
    public function dispute(OrganizationMember $actor, SupplierInvoice $invoice, string $reason): SupplierInvoice
    {
        return DB::transaction(function () use ($actor, $invoice, $reason): SupplierInvoice {
            $invoice = $this->lock($invoice);
            if ($invoice->status !== SupplierInvoiceStatus::PendingApproval) {
                throw new BusinessRuleViolation('Only an invoice waiting for approval can be disputed.', 'INVOICE_NOT_DISPUTABLE', status: 409);
            }
            $invoice->match_status = MatchStatus::Disputed;
            $invoice->status_reason = $reason;
            $invoice->save();

            $this->history->record(DocumentKind::SupplierInvoice, $invoice, 'disputed', $invoice->status->value, $invoice->status->value, $reason, (int) $actor->getAuthIdentifier());
            $this->audit->recordUpdate('supplier_invoice.disputed', 'purchasing', $invoice, ['reason' => $reason]);

            return $invoice;
        });
    }

    public function cancel(OrganizationMember $actor, SupplierInvoice $invoice, ?string $reason): SupplierInvoice
    {
        return DB::transaction(function () use ($actor, $invoice, $reason): SupplierInvoice {
            $invoice = $this->lock($invoice);
            $invoice->status->assertCanTransitionTo(SupplierInvoiceStatus::Cancelled);
            $from = $invoice->status->value;
            $invoice->status = SupplierInvoiceStatus::Cancelled;
            $invoice->status_reason = $reason;
            $invoice->save();

            $this->history->record(DocumentKind::SupplierInvoice, $invoice, 'cancelled', $from, $invoice->status->value, $reason, (int) $actor->getAuthIdentifier());
            $this->audit->recordUpdate('supplier_invoice.cancelled', 'purchasing', $invoice, ['reason' => $reason]);

            return $invoice;
        });
    }

    /**
     * Posts the liability to the supplier account (once).
     */
    public function post(OrganizationMember $actor, SupplierInvoice $invoice): SupplierInvoice
    {
        return DB::transaction(function () use ($actor, $invoice): SupplierInvoice {
            // Lock order: invoice -> order lines -> supplier account (inside the ledger).
            $invoice = $this->lock($invoice);
            if ($invoice->status->isPosted() || $invoice->status === SupplierInvoiceStatus::Reversed) {
                throw new BusinessRuleViolation('This invoice has already been posted.', 'INVOICE_ALREADY_POSTED', status: 409);
            }
            $invoice->status->assertCanTransitionTo(SupplierInvoiceStatus::Posted);
            if (! $invoice->match_status->isClear()) {
                throw new BusinessRuleViolation('The invoice has unresolved matching variances and cannot be posted as an ordinary payable.', 'MATCH_UNRESOLVED');
            }

            $orderLineIds = $invoice->lines()->whereNotNull('purchase_order_line_id')->pluck('purchase_order_line_id')->unique()->sort()->values();
            $orderLines = PurchaseOrderLine::query()->whereIn('id', $orderLineIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            // Facts may have moved since approval (e.g. a receipt reversed): a clean match must stay clean.
            if ($invoice->match_status === MatchStatus::Matched && $this->matcher->evaluate($invoice) !== []) {
                $this->matcher->run($invoice);
                throw new BusinessRuleViolation('The match results changed since approval. Review the variances and approve again.', 'MATCH_CHANGED', status: 409);
            }

            $account = SupplierAccount::query()->where('supplier_id', $invoice->supplier_id)->first();
            if ($account === null) {
                throw new BusinessRuleViolation('The supplier has no account to post to.', 'SUPPLIER_ACCOUNT_MISSING');
            }

            $entry = $this->ledger->post(
                $account,
                LedgerEntryType::PurchaseInvoice,
                Amounts::parse($invoice->total, $invoice->currency_code),
                'supplier_invoice',
                $invoice->id,
                Carbon::parse($invoice->invoice_date),
                $actor,
                "{$invoice->internal_reference} / {$invoice->invoice_number}",
                "Supplier invoice {$invoice->invoice_number}",
            );

            foreach ($invoice->lines()->get() as $line) {
                if ($line->purchase_order_line_id !== null) {
                    $orderLine = $orderLines->get($line->purchase_order_line_id);
                    $orderLine->quantity_invoiced = (string) BigDecimal::of($orderLine->quantity_invoiced)->plus($line->quantity)->toScale(4);
                    $orderLine->save();
                }
            }

            $invoice->status = SupplierInvoiceStatus::Posted;
            $invoice->posted_by = (int) $actor->getAuthIdentifier();
            $invoice->posted_at = now();
            $invoice->ledger_entry_id = $entry->id;
            $invoice->save();

            $this->history->record(DocumentKind::SupplierInvoice, $invoice, 'posted', SupplierInvoiceStatus::Approved->value, $invoice->status->value, null, $invoice->posted_by);
            $this->audit->recordUpdate('supplier_invoice.posted', 'purchasing', $invoice, ['ledger_entry' => $entry->ulid, 'total' => $invoice->total]);

            return $invoice;
        }, attempts: 3);
    }

    /**
     * Reverses a posted invoice that has no payments or credits applied.
     */
    public function reverse(OrganizationMember $actor, SupplierInvoice $invoice, string $reason): SupplierInvoice
    {
        return DB::transaction(function () use ($actor, $invoice, $reason): SupplierInvoice {
            $invoice = $this->lock($invoice);
            if ($invoice->status === SupplierInvoiceStatus::Reversed) {
                throw new BusinessRuleViolation('This invoice has already been reversed.', 'ALREADY_REVERSED', status: 409);
            }
            $invoice->status->assertCanTransitionTo(SupplierInvoiceStatus::Reversed);
            if (BigDecimal::of($invoice->amount_settled)->isPositive() || $this->hasPlannedAllocations($invoice)) {
                throw new BusinessRuleViolation('Payments or credits are allocated to this invoice. Reverse them first.', 'INVOICE_HAS_ALLOCATIONS', status: 409);
            }

            $orderLineIds = $invoice->lines()->whereNotNull('purchase_order_line_id')->pluck('purchase_order_line_id')->unique()->sort()->values();
            $orderLines = PurchaseOrderLine::query()->whereIn('id', $orderLineIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $original = SupplierLedgerEntry::query()->findOrFail($invoice->ledger_entry_id);
            $reversal = $this->ledger->reverse($original, 'supplier_invoice', $invoice->id, now(), $actor, "Reversal of {$invoice->internal_reference}: {$reason}");

            foreach ($invoice->lines()->get() as $line) {
                if ($line->purchase_order_line_id !== null) {
                    $orderLine = $orderLines->get($line->purchase_order_line_id);
                    $orderLine->quantity_invoiced = (string) BigDecimal::of($orderLine->quantity_invoiced)->minus($line->quantity)->toScale(4);
                    $orderLine->save();
                }
            }

            $invoice->status = SupplierInvoiceStatus::Reversed;
            $invoice->status_reason = $reason;
            $invoice->reversed_by = (int) $actor->getAuthIdentifier();
            $invoice->reversed_at = now();
            $invoice->reversal_ledger_entry_id = $reversal->id;
            $invoice->save();

            $this->history->record(DocumentKind::SupplierInvoice, $invoice, 'reversed', SupplierInvoiceStatus::Posted->value, $invoice->status->value, $reason, $invoice->reversed_by);
            $this->audit->recordUpdate('supplier_invoice.reversed', 'purchasing', $invoice, ['reason' => $reason, 'reversal_entry' => $reversal->ulid]);

            return $invoice;
        }, attempts: 3);
    }

    // ---------------------------------------------------------------- helpers

    private function lock(SupplierInvoice $invoice): SupplierInvoice
    {
        return SupplierInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
    }

    private function hasPlannedAllocations(SupplierInvoice $invoice): bool
    {
        return DB::table('supplier_payment_allocations')
            ->where('supplier_invoice_id', $invoice->id)
            ->whereIn('status', ['planned', 'applied'])
            ->exists();
    }

    private function duplicate(string $number): BusinessRuleViolation
    {
        return new BusinessRuleViolation(
            "A supplier invoice numbered {$number} already exists for this supplier.",
            'DUPLICATE_SUPPLIER_INVOICE',
            ['invoice_number' => ['This supplier invoice number is already recorded.']],
            409,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fill(SupplierInvoice $invoice, Supplier $supplier, array $data): void
    {
        $invoiceDate = (string) $data['invoice_date'];
        $terms = $this->terms->current($supplier, Carbon::parse($invoiceDate));
        if ($terms === null) {
            throw new BusinessRuleViolation('The supplier has no commercial terms in force.', 'SUPPLIER_TERMS_MISSING');
        }
        $currency = (string) ($data['currency_code'] ?? $terms->currency_code);
        if ($currency !== $terms->currency_code) {
            throw new BusinessRuleViolation("Invoices from this supplier are in {$terms->currency_code}.", 'CURRENCY_MISMATCH', ['currency_code' => ["Use {$terms->currency_code}."]]);
        }

        $order = null;
        if (! empty($data['purchase_order_id'])) {
            $order = PurchaseOrder::query()
                ->where('organization_id', $invoice->organization_id)
                ->where('ulid', (string) $data['purchase_order_id'])
                ->first();
            if ($order === null || $order->supplier_id !== $supplier->id) {
                throw ValidationException::withMessages(['purchase_order_id' => 'The selected purchase order does not exist for this supplier.']);
            }
            if (! ($order->status->isApprovedFamily() || ($order->status === PurchaseOrderStatus::Cancelled && $order->approved_at !== null))) {
                throw new BusinessRuleViolation('Invoices can be linked only to approved purchase orders.', 'PURCHASE_ORDER_NOT_APPROVED', ['purchase_order_id' => ['The order is not approved.']]);
            }
        }

        $receivedDate = (string) ($data['received_date'] ?? now()->toDateString());
        $invoice->supplier_id = $supplier->id;
        $invoice->supplier_terms_id = $terms->id;
        $invoice->purchase_order_id = $order?->id;
        $invoice->invoice_number = trim((string) $data['invoice_number']);
        $invoice->invoice_number_normalized = SupplierInvoice::normalizeNumber($invoice->invoice_number);
        if ($invoice->invoice_number_normalized === '') {
            throw ValidationException::withMessages(['invoice_number' => 'Enter the supplier invoice number.']);
        }
        $invoice->invoice_date = Carbon::parse($invoiceDate);
        $invoice->received_date = Carbon::parse($receivedDate);
        $invoice->due_date = Carbon::parse((string) ($data['due_date'] ?? $this->dueDate($invoiceDate, $terms)));
        if ($invoice->due_date->lt($invoice->invoice_date)) {
            throw ValidationException::withMessages(['due_date' => 'The due date cannot be before the invoice date.']);
        }
        if ($invoiceDate > $receivedDate) {
            throw ValidationException::withMessages(['invoice_date' => 'The invoice date cannot be after the date received.']);
        }
        $invoice->currency_code = $currency;
        $invoice->other_charges = PurchaseAmounts::str(BigDecimal::of((string) ($data['other_charges'] ?? '0')));
        $invoice->notes = $data['notes'] ?? null;
        $invoice->status_reason = null;
        // Totals are set by replaceLines().
        $invoice->subtotal ??= '0.0000';
        $invoice->total ??= '0.0000';
    }

    private function dueDate(string $invoiceDate, SupplierTerms $terms): string
    {
        $days = $terms->payment_terms_type === PaymentTermsType::Credit
            ? ($terms->credit_period_days ?? $terms->payment_due_days ?? 0)
            : ($terms->payment_due_days ?? 0);

        return Carbon::parse($invoiceDate)->addDays((int) $days)->toDateString();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function replaceLines(SupplierInvoice $invoice, array $data): void
    {
        $lines = (array) ($data['lines'] ?? []);
        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'Add at least one line.']);
        }
        DB::table('supplier_invoice_receipts')->where('supplier_invoice_id', $invoice->id)->delete();
        SupplierInvoiceLine::query()->where('supplier_invoice_id', $invoice->id)->delete();

        $orderLines = $invoice->purchase_order_id === null ? collect() : PurchaseOrderLine::query()->where('purchase_order_id', $invoice->purchase_order_id)->get()->keyBy('ulid');
        $receiptIds = [];
        $computed = [];
        $lineNo = 0;

        foreach (array_values($lines) as $index => $input) {
            $field = "lines.{$index}";
            $orderLine = null;
            if (! empty($input['purchase_order_line_id'])) {
                $orderLine = $orderLines->get((string) $input['purchase_order_line_id']);
                if ($orderLine === null) {
                    throw ValidationException::withMessages(["{$field}.purchase_order_line_id" => 'This line does not belong to the linked purchase order.']);
                }
            }
            $receiptLine = null;
            if (! empty($input['goods_received_note_line_id'])) {
                $receiptLine = GoodsReceivedNoteLine::query()
                    ->where('ulid', (string) $input['goods_received_note_line_id'])
                    ->whereHas('note', fn ($q) => $q->where('organization_id', $invoice->organization_id)->where('supplier_id', $invoice->supplier_id))
                    ->first();
                if ($receiptLine === null || ($orderLine !== null && $receiptLine->purchase_order_line_id !== $orderLine->id)) {
                    throw ValidationException::withMessages(["{$field}.goods_received_note_line_id" => 'This receipt line does not match the order line.']);
                }
                $receiptIds[$receiptLine->goods_received_note_id] = true;
            }
            $product = null;
            if ($orderLine !== null) {
                $product = Product::query()->findOrFail($orderLine->product_id);
            } elseif (! empty($input['product_id'])) {
                $product = Product::query()->where('organization_id', $invoice->organization_id)->where('ulid', (string) $input['product_id'])->first();
                if ($product === null) {
                    throw ValidationException::withMessages(["{$field}.product_id" => 'The selected product does not exist.']);
                }
            }
            $description = trim((string) ($input['description'] ?? '')) ?: ($product->description ?? '');
            if ($description === '') {
                throw ValidationException::withMessages(["{$field}.description" => 'Describe the line.']);
            }

            $quantity = PurchaseAmounts::assertQuantity((string) $input['quantity'], "{$field}.quantity");
            $amounts = PurchaseAmounts::line((string) $quantity, (string) $input['unit_price'], (string) ($input['discount_amount'] ?? '0'), (string) ($input['tax_rate'] ?? '0'), $field);

            $row = new SupplierInvoiceLine;
            $row->supplier_invoice_id = $invoice->id;
            $row->line_no = ++$lineNo;
            $row->purchase_order_line_id = $orderLine?->id;
            $row->goods_received_note_line_id = $receiptLine?->id;
            $row->product_id = $product?->id;
            $row->description = mb_substr($description, 0, 255);
            $row->quantity = (string) $quantity->toScale(4);
            $row->unit_price = PurchaseAmounts::str(BigDecimal::of((string) $input['unit_price']));
            $row->discount_amount = PurchaseAmounts::str(BigDecimal::of((string) ($input['discount_amount'] ?? '0')));
            $row->tax_rate = (string) BigDecimal::of((string) ($input['tax_rate'] ?? '0'))->toScale(4);
            $row->subtotal = $amounts['subtotal'];
            $row->tax_amount = $amounts['tax_amount'];
            $row->total = $amounts['total'];
            $row->save();
            $computed[] = $amounts + ['discount_amount' => $row->discount_amount];
        }

        foreach ((array) ($data['goods_received_note_ids'] ?? []) as $ulid) {
            $note = GoodsReceivedNote::query()
                ->where('organization_id', $invoice->organization_id)
                ->where('supplier_id', $invoice->supplier_id)
                ->where('ulid', (string) $ulid)
                ->first();
            if ($note === null || ($invoice->purchase_order_id !== null && $note->purchase_order_id !== $invoice->purchase_order_id)) {
                throw ValidationException::withMessages(['goods_received_note_ids' => 'A selected receipt does not belong to this supplier and order.']);
            }
            if ($note->status !== GoodsReceiptStatus::Posted) {
                throw ValidationException::withMessages(['goods_received_note_ids' => "Receipt {$note->number} is not posted."]);
            }
            $receiptIds[$note->id] = true;
        }
        foreach (array_keys($receiptIds) as $noteId) {
            DB::table('supplier_invoice_receipts')->insert(['supplier_invoice_id' => $invoice->id, 'goods_received_note_id' => $noteId]);
        }

        $totals = PurchaseAmounts::totals($computed);
        $invoice->subtotal = $totals['subtotal'];
        $invoice->discount_total = $totals['discount_total'];
        $invoice->tax_total = $totals['tax_total'];
        $invoice->total = PurchaseAmounts::str(BigDecimal::of($totals['total'])->plus($invoice->other_charges));

        if (isset($data['declared_total']) && ! BigDecimal::of((string) $data['declared_total'])->isEqualTo($invoice->total)) {
            throw new BusinessRuleViolation(
                "The lines and charges add up to {$invoice->total}, not the declared {$data['declared_total']}.",
                'TOTAL_MISMATCH',
                ['declared_total' => ["Computed total is {$invoice->total}."]],
            );
        }
        if (! BigDecimal::of($invoice->total)->isPositive()) {
            throw ValidationException::withMessages(['lines' => 'The invoice total must be greater than zero.']);
        }
        $invoice->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(SupplierInvoice $invoice): array
    {
        return [
            'internal_reference' => $invoice->internal_reference,
            'invoice_number' => $invoice->invoice_number,
            'supplier_id' => $invoice->supplier_id,
            'supplier_terms_id' => $invoice->supplier_terms_id,
            'purchase_order_id' => $invoice->purchase_order_id,
            'invoice_date' => $invoice->invoice_date->toDateString(),
            'due_date' => $invoice->due_date->toDateString(),
            'currency' => $invoice->currency_code,
            'subtotal' => $invoice->subtotal,
            'tax_total' => $invoice->tax_total,
            'other_charges' => $invoice->other_charges,
            'total' => $invoice->total,
        ];
    }
}
