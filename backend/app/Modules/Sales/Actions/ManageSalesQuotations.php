<?php

namespace App\Modules\Sales\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Customers\Models\Customer;
use App\Modules\Inventory\Services\BusinessDates;
use App\Modules\Organization\Models\Organization;
use App\Modules\Organization\Settings\OrganizationSettingKey;
use App\Modules\Organization\Settings\OrganizationSettings;
use App\Modules\Sales\Enums\PaymentTerms;
use App\Modules\Sales\Enums\QuotationStatus;
use App\Modules\Sales\Enums\SalesChannel;
use App\Modules\Sales\Enums\SalesDocumentKind;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesQuotation;
use App\Modules\Sales\Models\SalesQuotationItem;
use App\Modules\Sales\Models\SalesQuotationRevision;
use App\Modules\Sales\Services\SalesHistory;
use App\Modules\Sales\Services\SalesLinePricer;
use App\Modules\Sales\Services\SalesNumbers;
use App\Modules\Sales\Services\SalesScope;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Domain\Approval\ApprovalStatus;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\System\Enums\DocumentType;
use App\Modules\Warehouses\Models\Warehouse;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Quotations. No stock is moved or reserved. Prices are snapshotted when lines
 * are saved and copied unchanged when the quotation becomes a sales order.
 * Conversion is idempotent: a quotation yields exactly one order (unique key).
 *
 * Lock order: quotation -> customer -> (conversion) order tables.
 */
final class ManageSalesQuotations
{
    private const SCALE = 4;

    public function __construct(
        private readonly SalesNumbers $numbers,
        private readonly SalesHistory $history,
        private readonly SalesLinePricer $pricer,
        private readonly ManageSalesOrders $orders,
        private readonly OrganizationSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    /** @param  array<string, mixed>  $data */
    public function create(OrganizationMember $actor, Customer $customer, Warehouse $warehouse, array $data): SalesQuotation
    {
        $this->numbers->ensureSeries($actor->organizationId(), DocumentType::Quotation);

        return DB::transaction(function () use ($actor, $customer, $warehouse, $data): SalesQuotation {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            $this->assertCustomerServable($actor, $customer);

            $quotation = new SalesQuotation;
            $quotation->organization_id = $actor->organizationId();
            $quotation->number = $this->numbers->next($quotation->organization_id, DocumentType::Quotation);
            $quotation->status = QuotationStatus::Draft;
            $quotation->created_by = (int) $actor->getAuthIdentifier();
            $this->fillHeader($quotation, $customer, $warehouse, $data);
            $quotation->save();
            $this->replaceItems($actor, $quotation, (array) $data['lines']);

            $this->history->record(SalesDocumentKind::Quotation, $quotation, 'created', null, $quotation->status->value, null, $quotation->created_by);
            $this->audit->record('sales_quotation.created', 'sales', $quotation, [], $this->snapshot($quotation));

            return $quotation;
        }, attempts: 3);
    }

    /** @param  array<string, mixed>  $data */
    public function update(OrganizationMember $actor, SalesQuotation $quotation, Customer $customer, Warehouse $warehouse, array $data): SalesQuotation
    {
        return DB::transaction(function () use ($actor, $quotation, $customer, $warehouse, $data): SalesQuotation {
            $quotation = $this->lock($quotation);
            if (! $quotation->status->isEditable()) {
                throw new BusinessRuleViolation('Only draft quotations can be edited. Revise an approved or sent quotation first.', 'QUOTATION_LOCKED', status: 409);
            }
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            $this->assertCustomerServable($actor, $customer);
            $before = $this->snapshot($quotation);
            $this->fillHeader($quotation, $customer, $warehouse, $data);
            $quotation->save();
            $this->replaceItems($actor, $quotation, (array) $data['lines']);
            $this->audit->record('sales_quotation.updated', 'sales', $quotation, $before, $this->snapshot($quotation->refresh()), [], (int) $actor->getAuthIdentifier());

            return $quotation;
        });
    }

    public function submit(OrganizationMember $actor, SalesQuotation $quotation): SalesQuotation
    {
        return $this->move($actor, $quotation, QuotationStatus::Submitted, 'submitted', null, function (SalesQuotation $q) use ($actor): void {
            $this->assertNotExpired($q);
            $q->submitted_by = (int) $actor->getAuthIdentifier();
        });
    }

    public function approve(OrganizationMember $actor, SalesQuotation $quotation): SalesQuotation
    {
        return $this->move($actor, $quotation, QuotationStatus::Approved, 'approved', null, function (SalesQuotation $q) use ($actor): void {
            $id = (int) $actor->getAuthIdentifier();
            if ($q->created_by === $id || $q->submitted_by === $id) {
                throw new BusinessRuleViolation('A quotation must be approved by someone other than the person who created or submitted it.', 'SELF_APPROVAL', [], 403);
            }
            $this->assertNotExpired($q);
            $q->approved_by = $id;
            $q->approved_at = now();
        });
    }

    public function reject(OrganizationMember $actor, SalesQuotation $quotation, string $reason): SalesQuotation
    {
        return $this->move($actor, $quotation, QuotationStatus::Rejected, 'rejected', $reason);
    }

    public function cancel(OrganizationMember $actor, SalesQuotation $quotation, ?string $reason): SalesQuotation
    {
        return $this->move($actor, $quotation, QuotationStatus::Cancelled, 'cancelled', $reason);
    }

    /** Mark an approved quotation as sent to the customer. */
    public function send(OrganizationMember $actor, SalesQuotation $quotation): SalesQuotation
    {
        return $this->move($actor, $quotation, QuotationStatus::Sent, 'sent', null, fn (SalesQuotation $q) => $this->assertNotExpired($q));
    }

    /** The customer accepted the sent quotation. */
    public function accept(OrganizationMember $actor, SalesQuotation $quotation): SalesQuotation
    {
        return $this->move($actor, $quotation, QuotationStatus::Accepted, 'accepted', null, fn (SalesQuotation $q) => $this->assertNotExpired($q));
    }

    public function expire(OrganizationMember $actor, SalesQuotation $quotation): SalesQuotation
    {
        return $this->move($actor, $quotation, QuotationStatus::Expired, 'expired', 'Validity period ended', function (SalesQuotation $q): void {
            if ($q->valid_until->toDateString() >= BusinessDates::today($q->organization_id)) {
                throw new BusinessRuleViolation('The quotation is still valid.', 'QUOTATION_NOT_EXPIRED', status: 409);
            }
        });
    }

    /**
     * Back to draft for changes; the version being replaced is kept as a numbered revision.
     */
    public function revise(OrganizationMember $actor, SalesQuotation $quotation, string $reason): SalesQuotation
    {
        return DB::transaction(function () use ($actor, $quotation, $reason): SalesQuotation {
            $quotation = $this->lock($quotation);
            $quotation->status->assertCanTransitionTo(QuotationStatus::Draft);
            if (! in_array($quotation->status, [QuotationStatus::Approved, QuotationStatus::Sent], true)) {
                throw new BusinessRuleViolation('Only approved or sent quotations are revised.', 'QUOTATION_NOT_REVISABLE', status: 409);
            }
            $from = $quotation->status->value;
            $quotation->revision_no++;
            $revision = new SalesQuotationRevision(['revision_no' => $quotation->revision_no, 'reason' => $reason, 'snapshot' => $this->snapshot($quotation)]);
            $revision->sales_quotation_id = $quotation->id;
            $revision->revised_by = (int) $actor->getAuthIdentifier();
            $revision->save();

            $quotation->status = QuotationStatus::Draft;
            $quotation->status_reason = $reason;
            $quotation->approved_by = null;
            $quotation->approved_at = null;
            $quotation->submitted_by = null;
            $quotation->save();
            $this->history->record(SalesDocumentKind::Quotation, $quotation, 'revised', $from, $quotation->status->value, $reason, (int) $actor->getAuthIdentifier());
            $this->audit->recordUpdate('sales_quotation.revised', 'sales', $quotation, ['reason' => $reason, 'revision_no' => $quotation->revision_no]);

            return $quotation;
        });
    }

    /**
     * Convert an accepted quotation into a draft sales order, copying its price
     * snapshots. Idempotent: converting again returns the same order.
     *
     * @return array{0: SalesOrder, 1: bool} the order and whether it was created by this call
     */
    public function convert(OrganizationMember $actor, SalesQuotation $quotation): array
    {
        $this->numbers->ensureSeries($quotation->organization_id, DocumentType::SalesOrder);

        return DB::transaction(function () use ($actor, $quotation): array {
            $quotation = $this->lock($quotation);
            if ($quotation->status === QuotationStatus::Converted) {
                return [SalesOrder::query()->findOrFail($quotation->sales_order_id), false];
            }
            $quotation->status->assertCanTransitionTo(QuotationStatus::Converted);
            $this->assertNotExpired($quotation);

            $order = $this->orders->createFromQuotation($actor, $quotation);
            $quotation->status = QuotationStatus::Converted;
            $quotation->sales_order_id = $order->id;
            $quotation->save();
            $this->history->record(SalesDocumentKind::Quotation, $quotation, 'converted', QuotationStatus::Accepted->value, $quotation->status->value, "Order {$order->number}", (int) $actor->getAuthIdentifier());
            $this->audit->recordUpdate('sales_quotation.converted', 'sales', $quotation, ['order' => $order->number]);

            return [$order, true];
        }, attempts: 3);
    }

    /**
     * @param  (callable(SalesQuotation): void)|null  $before  extra checks and field changes
     */
    private function move(OrganizationMember $actor, SalesQuotation $quotation, QuotationStatus $to, string $action, ?string $reason, ?callable $before = null): SalesQuotation
    {
        return DB::transaction(function () use ($actor, $quotation, $to, $action, $reason, $before): SalesQuotation {
            $quotation = $this->lock($quotation);
            $quotation->status->assertCanTransitionTo($to);
            if ($before !== null) {
                $before($quotation);
            }
            if ($to === QuotationStatus::Submitted && SalesQuotationItem::query()->where('sales_quotation_id', $quotation->id)->doesntExist()) {
                throw new BusinessRuleViolation('A quotation needs at least one line.', 'QUOTATION_EMPTY');
            }
            $from = $quotation->status->value;
            $quotation->status = $to;
            $quotation->status_reason = $reason;
            $quotation->save();
            $this->history->record(SalesDocumentKind::Quotation, $quotation, $action, $from, $to->value, $reason, (int) $actor->getAuthIdentifier());
            $this->audit->recordUpdate("sales_quotation.{$action}", 'sales', $quotation, ['reason' => $reason]);

            return $quotation;
        });
    }

    private function assertNotExpired(SalesQuotation $quotation): void
    {
        if ($quotation->valid_until->toDateString() < BusinessDates::today($quotation->organization_id)) {
            throw new BusinessRuleViolation('This quotation has expired.', 'QUOTATION_EXPIRED', status: 409);
        }
    }

    private function lock(SalesQuotation $quotation): SalesQuotation
    {
        return SalesQuotation::query()->lockForUpdate()->findOrFail($quotation->id);
    }

    private function assertCustomerServable(OrganizationMember $actor, Customer $customer): void
    {
        if (! SalesScope::customers($actor, Customer::query())->whereKey($customer->id)->exists()) {
            throw new BusinessRuleViolation('This customer is not assigned to you.', 'CUSTOMER_OUT_OF_SCOPE', status: 403);
        }
        if ($customer->status !== ApprovalStatus::Active) {
            throw new BusinessRuleViolation('Quotations can only be made for approved, active customers.', 'CUSTOMER_NOT_ACTIVE');
        }
    }

    /** @param  array<string, mixed>  $data */
    private function fillHeader(SalesQuotation $quotation, Customer $customer, Warehouse $warehouse, array $data): void
    {
        $organization = Organization::query()->findOrFail($quotation->organization_id);
        if ($customer->currency_code !== $organization->base_currency) {
            throw new BusinessRuleViolation('Foreign-currency sales are not supported.', 'FX_NOT_SUPPORTED');
        }
        if (! $warehouse->is_active) {
            throw new BusinessRuleViolation('The selected warehouse is inactive.', 'MASTER_DATA_INACTIVE', ['warehouse_id' => ['The warehouse is inactive.']]);
        }
        $channel = SalesChannel::from((string) $data['sales_channel']);
        $terms = PaymentTerms::from((string) $data['payment_terms']);
        if ($channel === SalesChannel::Retail && $terms === PaymentTerms::Credit) {
            throw new BusinessRuleViolation('Retail quotations are cash.', 'RETAIL_CASH_ONLY', ['payment_terms' => ['Retail must be paid in cash.']]);
        }
        $date = (string) $data['quotation_date'];
        BusinessDates::assertNotFuture($quotation->organization_id, $date, 'quotation_date');
        $validUntil = $data['valid_until'] ?? Carbon::parse($date)->addDays((int) $this->settings->get($organization, OrganizationSettingKey::QuotationValidityDays))->toDateString();
        if ($validUntil < $date) {
            throw new BusinessRuleViolation('The expiry date cannot be before the quotation date.', 'VALID_UNTIL_INVALID', ['valid_until' => ['Must not be before the quotation date.']]);
        }

        $quotation->branch_id = $warehouse->branch_id;
        $quotation->customer_id = $customer->id;
        $quotation->customer_code = $customer->code;
        $quotation->customer_name = $customer->shop_name;
        $quotation->delivery_address = $data['delivery_address'] ?? trim(implode(', ', array_filter([$customer->address_line1, $customer->address_line2, $customer->city])));
        $quotation->sales_representative_id = $customer->sales_representative_id;
        $quotation->sales_channel = $channel;
        $quotation->payment_terms = $terms;
        $quotation->warehouse_id = $warehouse->id;
        $quotation->quotation_date = Carbon::parse($date);
        $quotation->valid_until = Carbon::parse($validUntil);
        $quotation->currency_code = $organization->base_currency;
        $quotation->notes = $data['notes'] ?? null;
        $quotation->terms = $data['terms'] ?? null;
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function replaceItems(OrganizationMember $actor, SalesQuotation $quotation, array $lines): void
    {
        SalesQuotationItem::query()->where('sales_quotation_id', $quotation->id)->delete();
        $subtotal = BigDecimal::zero();
        foreach ($lines as $index => $line) {
            $priced = $this->pricer->price($actor, $quotation->organization_id, $quotation->sales_channel, $quotation->payment_terms, $quotation->quotation_date, $line, "lines.{$index}");
            $item = new SalesQuotationItem($priced['attributes'] + ['line_no' => $index + 1]);
            $item->sales_quotation_id = $quotation->id;
            $item->product_id = $priced['product']->id;
            $item->unit_of_measure_id = $priced['product']->unit_of_measure_id;
            $item->override_by = $priced['override_by'];
            $item->save();
            $subtotal = $subtotal->plus($item->line_total);
        }
        $quotation->subtotal = (string) $subtotal->toScale(self::SCALE);
        $quotation->tax_total = '0.0000'; // no tax rules are configured or invented
        $quotation->total = (string) $subtotal->toScale(self::SCALE);
        $quotation->save();
    }

    /** @return array<string, mixed> */
    private function snapshot(SalesQuotation $quotation): array
    {
        return [
            'number' => $quotation->number,
            'customer_id' => $quotation->customer_id,
            'valid_until' => $quotation->valid_until->toDateString(),
            'total' => $quotation->total,
            'revision_no' => $quotation->revision_no,
            'lines' => SalesQuotationItem::query()->where('sales_quotation_id', $quotation->id)->orderBy('line_no')->get()->map(fn (SalesQuotationItem $i): array => [
                'product' => $i->product_id,
                'quantity' => $i->quantity_requested,
                'unit_price' => $i->unit_price,
                'list_price' => $i->list_price,
            ])->all(),
        ];
    }
}
