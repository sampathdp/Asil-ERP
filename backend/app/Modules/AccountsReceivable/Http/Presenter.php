<?php

namespace App\Modules\AccountsReceivable\Http;

use App\Modules\AccountsReceivable\Models\CollectionDiscrepancy;
use App\Modules\AccountsReceivable\Models\CustomerAdjustment;
use App\Modules\AccountsReceivable\Models\CustomerAllocation;
use App\Modules\AccountsReceivable\Models\CustomerCheque;
use App\Modules\AccountsReceivable\Models\CustomerCreditPosting;
use App\Modules\AccountsReceivable\Models\CustomerPayment;
use App\Modules\AccountsReceivable\Models\ReceivableEntry;
use Illuminate\Support\Facades\DB;

/**
 * API shapes for receivable records. Public ids are ULIDs; internal ids and bank
 * details beyond the masked reference never leave the server.
 */
final class Presenter
{
    /** @return array<string, mixed> */
    public static function payment(CustomerPayment $p, bool $detail = false): array
    {
        $customer = DB::table('customers')->where('id', $p->customer_id)->first(['ulid', 'code', 'shop_name']);
        $out = [
            'id' => $p->ulid, 'number' => $p->number,
            'customer' => ['id' => $customer->ulid, 'code' => $customer->code, 'name' => $customer->shop_name],
            'method' => $p->method, 'method_label' => $p->method->label(), 'currency_code' => $p->currency_code,
            'amount' => $p->amount, 'reported_amount' => $p->reported_amount, 'allocated_amount' => $p->allocated_amount, 'unallocated_amount' => $p->unallocated(),
            'collection_date' => $p->collection_date->toDateString(),
            'reference' => $p->reference, 'bank_name' => $p->bank_name,
            'account_reference' => $p->account_last4 === null ? null : '****'.$p->account_last4,
            'transfer_date' => $p->transfer_date?->toDateString(),
            'has_slip' => $p->slip_file_id !== null,
            'status' => $p->status, 'status_label' => $p->status->label(), 'status_reason' => $p->status_reason,
            'representative' => $p->collected_by_representative_id === null ? null : DB::table('sales_representatives')->where('id', $p->collected_by_representative_id)->value('name'),
            'created_at' => $p->created_at?->toIso8601String(), 'submitted_at' => $p->submitted_at?->toIso8601String(), 'verified_at' => $p->verified_at?->toIso8601String(),
        ];
        if ($detail) {
            $out['notes'] = $p->notes;
            $out['slip_file_id'] = $p->slip_file_id === null ? null : DB::table('file_records')->where('id', $p->slip_file_id)->value('ulid');
            $out['created_by'] = self::user($p->created_by);
            $out['submitted_by'] = self::user($p->submitted_by);
            $out['verified_by'] = self::user($p->verified_by);
            $cheque = CustomerCheque::query()->where('customer_payment_id', $p->id)->first();
            $out['cheque'] = $cheque === null ? null : self::cheque($cheque);
            $out['allocations'] = CustomerAllocation::query()->where('customer_payment_id', $p->id)->orderBy('id')->get()
                ->map(fn (CustomerAllocation $a) => self::allocation($a))->all();
            $disc = CollectionDiscrepancy::query()->where('customer_payment_id', $p->id)->first();
            $out['discrepancy'] = $disc === null ? null : self::discrepancy($disc);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function cheque(CustomerCheque $c): array
    {
        return [
            'id' => $c->ulid, 'cheque_number' => $c->cheque_number, 'bank_name' => $c->bank_name, 'bank_branch' => $c->bank_branch,
            'cheque_date' => $c->cheque_date->toDateString(), 'received_date' => $c->received_date->toDateString(), 'amount' => $c->amount,
            'status' => $c->status, 'status_label' => $c->status->label(), 'status_reason' => $c->status_reason,
            'deposit_account' => $c->deposit_account, 'deposit_reference' => $c->deposit_reference,
            'deposited_on' => $c->deposited_on?->toDateString(), 'cleared_on' => $c->cleared_on?->toDateString(), 'dishonoured_on' => $c->dishonoured_on?->toDateString(),
            'payment' => ['id' => DB::table('customer_payments')->where('id', $c->customer_payment_id)->value('ulid'), 'number' => DB::table('customer_payments')->where('id', $c->customer_payment_id)->value('number')],
            'customer' => ['name' => DB::table('customers')->where('id', $c->customer_id)->value('shop_name')],
        ];
    }

    /** @return array<string, mixed> */
    public static function allocation(CustomerAllocation $a): array
    {
        $invoice = DB::table('customer_invoice_receivables')->where('id', $a->invoice_receivable_id)->first(['number', 'sales_invoice_id']);

        return [
            'id' => $a->ulid, 'amount' => $a->amount, 'status' => $a->status,
            'invoice' => ['id' => DB::table('sales_invoices')->where('id', $invoice->sales_invoice_id)->value('ulid'), 'number' => $invoice->number],
            'source' => $a->customer_payment_id !== null ? 'payment' : 'credit_note',
            'applied_at' => $a->applied_at?->toIso8601String(), 'released_at' => $a->released_at?->toIso8601String(), 'release_reason' => $a->release_reason,
        ];
    }

    /** @return array<string, mixed> */
    public static function discrepancy(CollectionDiscrepancy $d): array
    {
        return [
            'id' => $d->ulid, 'reported_amount' => $d->reported_amount, 'received_amount' => $d->received_amount, 'difference' => $d->difference,
            'status' => $d->status, 'resolution' => $d->resolution,
            'payment' => ['id' => DB::table('customer_payments')->where('id', $d->customer_payment_id)->value('ulid'), 'number' => DB::table('customer_payments')->where('id', $d->customer_payment_id)->value('number')],
            'representative' => $d->sales_representative_id === null ? null : DB::table('sales_representatives')->where('id', $d->sales_representative_id)->value('name'),
        ];
    }

    /** @return array<string, mixed> */
    public static function adjustment(CustomerAdjustment $a): array
    {
        $customer = DB::table('customers')->where('id', $a->customer_id)->first(['ulid', 'code', 'shop_name']);

        return [
            'id' => $a->ulid, 'number' => $a->number, 'customer' => ['id' => $customer->ulid, 'code' => $customer->code, 'name' => $customer->shop_name],
            'adjustment_type' => $a->adjustment_type, 'currency_code' => $a->currency_code, 'amount' => $a->amount,
            'adjustment_date' => $a->adjustment_date->toDateString(), 'reason' => $a->reason, 'status' => $a->status, 'status_reason' => $a->status_reason,
            'created_by' => self::user($a->created_by), 'approved_by' => self::user($a->approved_by),
        ];
    }

    /** @return array<string, mixed> */
    public static function posting(CustomerCreditPosting $k): array
    {
        $note = DB::table('customer_credit_notes')->where('id', $k->customer_credit_note_id)->first(['ulid', 'number']);
        $invoice = DB::table('sales_invoices')->where('id', $k->sales_invoice_id)->first(['ulid', 'number']);

        return [
            'id' => $k->ulid, 'credit_note' => ['id' => $note->ulid, 'number' => $note->number], 'invoice' => ['id' => $invoice->ulid, 'number' => $invoice->number],
            'customer' => ['name' => DB::table('customers')->where('id', $k->customer_id)->value('shop_name')],
            'currency_code' => $k->currency_code, 'amount' => $k->amount, 'allocated_amount' => $k->allocated_amount, 'unallocated_amount' => $k->unallocated(),
            'status' => $k->status, 'status_reason' => $k->status_reason, 'posted_at' => $k->posted_at?->toIso8601String(),
            'allocations' => CustomerAllocation::query()->where('customer_credit_posting_id', $k->id)->orderBy('id')->get()->map(fn (CustomerAllocation $a) => self::allocation($a))->all(),
        ];
    }

    /** @return array<string, mixed> */
    public static function entry(ReceivableEntry $e): array
    {
        return [
            'id' => $e->ulid, 'entry_type' => $e->entry_type, 'type_label' => $e->entry_type->label(), 'direction' => $e->direction, 'amount' => $e->amount,
            'currency_code' => $e->currency_code, 'entry_date' => $e->entry_date->toDateString(), 'posting_date' => $e->posting_date->toDateString(),
            'due_date' => $e->due_date?->toDateString(), 'number' => $e->number, 'description' => $e->description,
            'source_type' => $e->source_type, 'reverses' => $e->reverses_entry_id === null ? null : DB::table('customer_receivable_entries')->where('id', $e->reverses_entry_id)->value('ulid'),
            'gl_status' => $e->gl_status,
        ];
    }

    /** @return array{id: string, name: string}|null */
    private static function user(?int $id): ?array
    {
        if ($id === null) {
            return null;
        }
        $user = DB::table('users')->where('id', $id)->first(['ulid', 'name']);

        return $user === null ? null : ['id' => $user->ulid, 'name' => $user->name];
    }
}
