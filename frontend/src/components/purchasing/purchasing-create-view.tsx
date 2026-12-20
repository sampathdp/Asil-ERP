"use client";

import { useMutation, useQuery } from "@tanstack/react-query";
import { Plus, Trash2 } from "lucide-react";
import { useRouter } from "next/navigation";
import { useState } from "react";
import { toast } from "sonner";
import { RequirePermission } from "@/components/layout/require-permission";
import { ProductPicker, type PickedProduct } from "@/components/master-data/product-picker";
import { LField, SupplierSelect } from "@/components/purchasing/purchasing-bits";
import { Button } from "@/components/ui/button";
import { Input, Select, Textarea } from "@/components/ui/form-controls";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { api, isApiError } from "@/lib/api/client";
import type { ApiItem, ApiList } from "@/lib/api/types";
import { errorMessage } from "@/lib/forms";
import { useWarehouseOptions } from "@/lib/hooks/use-options";
import { formatAmount } from "@/lib/money";
import { type PurchasingKind, isDecimal, kinds, lineAmounts, sumAmounts, toUnits } from "@/lib/purchasing";
import type { PurchasingDocument } from "@/lib/purchasing-types";

const today = () => new Date().toISOString().slice(0, 10);

/** Shows API validation errors (field -> first message) in one list. */
function ErrorSummary({ errors }: { errors: Record<string, string[]> }) {
  const entries = Object.entries(errors);
  if (entries.length === 0) return null;
  return (
    <ul className="rounded-control border border-danger/30 bg-danger-soft p-3 text-sm text-danger" role="alert">
      {entries.map(([field, messages]) => <li key={field}>{messages[0]}</li>)}
    </ul>
  );
}

function useCreate(kind: PurchasingKind) {
  const router = useRouter();
  const config = kinds[kind];
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const mutation = useMutation({
    mutationFn: (body: unknown) => api.post<ApiItem<PurchasingDocument>>(config.path, body),
    onSuccess: (response) => {
      toast.success(response.message ?? "Saved.");
      router.push(`/purchasing/${kind}/${response.data.id}`);
    },
    onError: (error) => {
      if (isApiError(error) && error.status === 422) setErrors(error.errors);
      else toast.error(errorMessage(error));
    },
  });
  return { mutation, errors, setErrors };
}

// --- purchase order ---------------------------------------------------------

interface OrderLine { product: PickedProduct | null; quantity: string; unit_price: string; discount_amount: string; tax_rate: string }
const emptyOrderLine = (): OrderLine => ({ product: null, quantity: "", unit_price: "", discount_amount: "", tax_rate: "" });

function OrderForm() {
  const { mutation, errors, setErrors } = useCreate("orders");
  const warehouses = useWarehouseOptions();
  const [supplier, setSupplier] = useState("");
  const [warehouse, setWarehouse] = useState("");
  const [orderDate, setOrderDate] = useState(today());
  const [expected, setExpected] = useState("");
  const [reference, setReference] = useState("");
  const [lines, setLines] = useState<OrderLine[]>([emptyOrderLine()]);

  const update = (index: number, patch: Partial<OrderLine>) => setLines((current) => current.map((l, i) => (i === index ? { ...l, ...patch } : l)));
  const amounts = lines.map((l) => lineAmounts({ quantity: l.quantity, unit_price: l.unit_price, discount_amount: l.discount_amount, tax_rate: l.tax_rate }));
  const valid = supplier && warehouse && lines.every((l) => l.product && isDecimal(l.quantity) && isDecimal(l.unit_price));

  const submit = () => {
    setErrors({});
    mutation.mutate({
      supplier_id: supplier,
      warehouse_id: warehouse,
      order_date: orderDate,
      expected_delivery_date: expected || null,
      supplier_reference: reference || null,
      lines: lines.map((l) => ({
        product_id: l.product?.id,
        quantity_ordered: l.quantity,
        unit_price: l.unit_price,
        discount_amount: l.discount_amount || undefined,
        tax_rate: l.tax_rate || undefined,
      })),
    });
  };

  return (
    <div className="space-y-6">
      <Card>
        <CardHeader title="Order" />
        <div className="grid gap-4 p-5 sm:grid-cols-2">
          <LField label="Supplier" required><SupplierSelect value={supplier} onChange={setSupplier} /></LField>
          <LField label="Receiving warehouse" required>
            <Select aria-label="Warehouse" value={warehouse} onChange={(e) => setWarehouse(e.target.value)}>
              <option value="">Select a warehouse</option>
              {warehouses.data?.map((w) => <option key={w.id} value={w.id}>{w.name}</option>)}
            </Select>
          </LField>
          <LField label="Order date" required><Input type="date" value={orderDate} onChange={(e) => setOrderDate(e.target.value)} /></LField>
          <LField label="Expected delivery"><Input type="date" value={expected} onChange={(e) => setExpected(e.target.value)} /></LField>
          <LField label="Supplier quotation / reference"><Input value={reference} maxLength={100} onChange={(e) => setReference(e.target.value)} /></LField>
        </div>
      </Card>
      <Card>
        <CardHeader title="Lines" actions={<Button variant="secondary" icon={<Plus className="size-4" />} onClick={() => setLines((c) => [...c, emptyOrderLine()])}>Add line</Button>} />
        <div className="divide-y divide-border">
          {lines.map((l, i) => (
            <div key={i} className="grid gap-3 p-5 md:grid-cols-12">
              <div className="md:col-span-4"><ProductPicker value={l.product} onChange={(product) => update(i, { product })} /></div>
              <LField label="Quantity" className="md:col-span-2"><Input inputMode="decimal" value={l.quantity} onChange={(e) => update(i, { quantity: e.target.value })} /></LField>
              <LField label="Unit price" className="md:col-span-2"><Input inputMode="decimal" value={l.unit_price} onChange={(e) => update(i, { unit_price: e.target.value })} /></LField>
              <LField label="Discount" className="md:col-span-1"><Input inputMode="decimal" value={l.discount_amount} onChange={(e) => update(i, { discount_amount: e.target.value })} /></LField>
              <LField label="Tax %" className="md:col-span-1"><Input inputMode="decimal" value={l.tax_rate} onChange={(e) => update(i, { tax_rate: e.target.value })} /></LField>
              <div className="flex items-end justify-between gap-2 md:col-span-2">
                <span className="tabular-nums text-sm">{formatAmount(amounts[i]?.total ?? "0")}</span>
                {lines.length > 1 && <Button variant="ghost" size="sm" aria-label="Remove line" icon={<Trash2 className="size-4" />} onClick={() => setLines((c) => c.filter((_, n) => n !== i))} />}
              </div>
            </div>
          ))}
        </div>
        <p className="border-t border-border px-5 py-3 text-right text-sm font-medium">Total (estimate): {formatAmount(sumAmounts(amounts.map((a) => a.total)))}</p>
      </Card>
      <ErrorSummary errors={errors} />
      <div className="flex justify-end"><Button disabled={!valid} loading={mutation.isPending} onClick={submit}>Save draft order</Button></div>
    </div>
  );
}

// --- goods received note ----------------------------------------------------

interface ReceiptRow { accepted: string; rejected: string; damaged: string; pending: string; notes: string }
const emptyReceiptRow = (): ReceiptRow => ({ accepted: "", rejected: "", damaged: "", pending: "", notes: "" });
const orZero = (v: string) => (v === "" ? "0" : v);

function ReceiptForm() {
  const { mutation, errors, setErrors } = useCreate("receipts");
  const [orderId, setOrderId] = useState("");
  const [delivery, setDelivery] = useState("");
  const [date, setDate] = useState(today());
  const [rows, setRows] = useState<Record<string, ReceiptRow>>({});

  const orders = useQuery({
    queryKey: ["purchasing", "orders", "receivable"],
    queryFn: () => api.get<ApiList<PurchasingDocument>>(kinds.orders.path, { query: { per_page: 100, sort: "-created_at" } }).then((r) => r.data.filter((o) => o.status === "approved" || o.status === "partially_received")),
  });
  const order = useQuery({
    queryKey: ["purchasing", "orders", "detail", orderId],
    queryFn: () => api.get<ApiItem<PurchasingDocument>>(`${kinds.orders.path}/${orderId}`).then((r) => r.data),
    enabled: orderId !== "",
  });

  const row = (id: string) => rows[id] ?? emptyReceiptRow();
  const set = (id: string, patch: Partial<ReceiptRow>) => setRows((c) => ({ ...c, [id]: { ...row(id), ...patch } }));
  const entered = (order.data?.lines ?? []).filter((l) => Object.values({ a: row(l.id).accepted, r: row(l.id).rejected, d: row(l.id).damaged, p: row(l.id).pending }).some((v) => v !== "" && v !== "0"));
  const allValid = entered.every((l) => [row(l.id).accepted, row(l.id).rejected, row(l.id).damaged, row(l.id).pending].every((v) => v === "" || isDecimal(v)));

  const submit = () => {
    setErrors({});
    mutation.mutate({
      purchase_order_id: orderId,
      received_date: date,
      delivery_note_reference: delivery || null,
      lines: entered.map((l) => ({
        purchase_order_line_id: l.id,
        quantity_accepted: orZero(row(l.id).accepted),
        quantity_rejected: orZero(row(l.id).rejected),
        quantity_damaged: orZero(row(l.id).damaged),
        quantity_pending_inspection: orZero(row(l.id).pending),
        inspection_notes: row(l.id).notes || null,
      })),
    });
  };

  return (
    <div className="space-y-6">
      <Card>
        <CardHeader title="Delivery" description="Stock changes only when the receipt is approved and posted." />
        <div className="grid gap-4 p-5 sm:grid-cols-3">
          <LField label="Purchase order" required>
            <Select aria-label="Purchase order" value={orderId} onChange={(e) => { setOrderId(e.target.value); setRows({}); }}>
              <option value="">{orders.isPending ? "Loading orders…" : "Select an approved order"}</option>
              {orders.data?.map((o) => <option key={o.id} value={o.id}>{o.number} · {o.supplier?.name}</option>)}
            </Select>
          </LField>
          <LField label="Received on" required><Input type="date" value={date} onChange={(e) => setDate(e.target.value)} /></LField>
          <LField label="Delivery note no."><Input value={delivery} maxLength={100} onChange={(e) => setDelivery(e.target.value)} /></LField>
        </div>
      </Card>
      {order.data?.lines && (
        <Card>
          <CardHeader title="Quantities received" description="Rejected and damaged goods are recorded but never become stock." />
          <div className="divide-y divide-border">
            {order.data.lines.map((l) => (
              <div key={l.id} className="grid gap-3 p-5 md:grid-cols-12">
                <div className="md:col-span-3"><p className="font-mono text-sm">{l.part_number}</p><p className="text-xs text-muted">Outstanding {l.quantity_outstanding}</p></div>
                {(["accepted", "rejected", "damaged", "pending"] as const).map((k) => (
                  <LField key={k} label={k === "pending" ? "Pending inspection" : k.charAt(0).toUpperCase() + k.slice(1)} className="md:col-span-2">
                    <Input inputMode="decimal" value={row(l.id)[k]} onChange={(e) => set(l.id, { [k]: e.target.value })} />
                  </LField>
                ))}
                <LField label="Inspection notes" className="md:col-span-12"><Input value={row(l.id).notes} maxLength={500} onChange={(e) => set(l.id, { notes: e.target.value })} /></LField>
              </div>
            ))}
          </div>
        </Card>
      )}
      <ErrorSummary errors={errors} />
      <div className="flex justify-end"><Button disabled={!orderId || entered.length === 0 || !allValid} loading={mutation.isPending} onClick={submit}>Save draft receipt</Button></div>
    </div>
  );
}

// --- supplier invoice -------------------------------------------------------

function InvoiceForm() {
  const { mutation, errors, setErrors } = useCreate("invoices");
  const [supplier, setSupplier] = useState("");
  const [orderId, setOrderId] = useState("");
  const [number, setNumber] = useState("");
  const [date, setDate] = useState(today());
  const [due, setDue] = useState("");
  const [other, setOther] = useState("");
  const [qtys, setQtys] = useState<Record<string, { quantity: string; price: string }>>({});

  const orders = useQuery({
    queryKey: ["purchasing", "orders", "invoiceable", supplier],
    queryFn: () => api.get<ApiList<PurchasingDocument>>(kinds.orders.path, { query: { per_page: 100, filter: { supplier_id: supplier } } }).then((r) => r.data.filter((o) => ["approved", "partially_received", "fully_received", "closed"].includes(o.status))),
    enabled: supplier !== "",
  });
  const order = useQuery({
    queryKey: ["purchasing", "orders", "detail", orderId],
    queryFn: () => api.get<ApiItem<PurchasingDocument>>(`${kinds.orders.path}/${orderId}`).then((r) => r.data),
    enabled: orderId !== "",
  });
  const receipts = useQuery({
    queryKey: ["purchasing", "receipts", "for-order", orderId],
    queryFn: () => api.get<ApiList<PurchasingDocument>>(kinds.receipts.path, { query: { per_page: 100, filter: { supplier_id: supplier, status: "posted" } } }).then((r) => r.data.filter((g) => g.purchase_order?.id === orderId)),
    enabled: orderId !== "",
  });

  const lineValue = (id: string, fallbackPrice: string) => qtys[id] ?? { quantity: "", price: fallbackPrice };
  const picked = (order.data?.lines ?? []).filter((l) => lineValue(l.id, "").quantity !== "");
  const valid = supplier && number.trim() && picked.length > 0 && picked.every((l) => isDecimal(lineValue(l.id, "").quantity) && isDecimal(lineValue(l.id, l.unit_price?.amount ?? "").price));

  const submit = () => {
    setErrors({});
    mutation.mutate({
      supplier_id: supplier,
      purchase_order_id: orderId,
      goods_received_note_ids: (receipts.data ?? []).map((g) => g.id),
      invoice_number: number.trim(),
      invoice_date: date,
      due_date: due || undefined,
      other_charges: other || undefined,
      lines: picked.map((l) => ({
        purchase_order_line_id: l.id,
        quantity: lineValue(l.id, "").quantity,
        unit_price: lineValue(l.id, l.unit_price?.amount ?? "").price,
        tax_rate: l.tax_rate ?? undefined,
      })),
    });
  };

  return (
    <div className="space-y-6">
      <Card>
        <CardHeader title="Invoice" description="The invoice is matched to the order and received goods when submitted." />
        <div className="grid gap-4 p-5 sm:grid-cols-2">
          <LField label="Supplier" required><SupplierSelect value={supplier} onChange={(id) => { setSupplier(id); setOrderId(""); }} /></LField>
          <LField label="Purchase order" required>
            <Select aria-label="Purchase order" value={orderId} disabled={!supplier} onChange={(e) => { setOrderId(e.target.value); setQtys({}); }}>
              <option value="">{supplier ? "Select an order" : "Choose a supplier first"}</option>
              {orders.data?.map((o) => <option key={o.id} value={o.id}>{o.number}</option>)}
            </Select>
          </LField>
          <LField label="Supplier invoice number" required><Input value={number} maxLength={100} onChange={(e) => setNumber(e.target.value)} /></LField>
          <LField label="Invoice date" required><Input type="date" value={date} onChange={(e) => setDate(e.target.value)} /></LField>
          <LField label="Due date" hint="Defaults from the supplier's payment terms."><Input type="date" value={due} onChange={(e) => setDue(e.target.value)} /></LField>
          <LField label="Other charges"><Input inputMode="decimal" value={other} onChange={(e) => setOther(e.target.value)} /></LField>
        </div>
      </Card>
      {order.data?.lines && (
        <Card>
          <CardHeader title="Invoiced quantities" description="Enter the quantity and price printed on the supplier's invoice." />
          <div className="divide-y divide-border">
            {order.data.lines.map((l) => (
              <div key={l.id} className="grid gap-3 p-5 md:grid-cols-12">
                <div className="md:col-span-6"><p className="font-mono text-sm">{l.part_number}</p><p className="text-xs text-muted">Received {l.quantity_received} · ordered price {l.unit_price?.amount ?? "—"}</p></div>
                <LField label="Quantity" className="md:col-span-3"><Input inputMode="decimal" value={lineValue(l.id, l.unit_price?.amount ?? "").quantity} onChange={(e) => setQtys((c) => ({ ...c, [l.id]: { ...lineValue(l.id, l.unit_price?.amount ?? ""), quantity: e.target.value } }))} /></LField>
                <LField label="Unit price" className="md:col-span-3"><Input inputMode="decimal" value={lineValue(l.id, l.unit_price?.amount ?? "").price} onChange={(e) => setQtys((c) => ({ ...c, [l.id]: { ...lineValue(l.id, l.unit_price?.amount ?? ""), price: e.target.value } }))} /></LField>
              </div>
            ))}
          </div>
        </Card>
      )}
      <ErrorSummary errors={errors} />
      <div className="flex justify-end"><Button disabled={!valid} loading={mutation.isPending} onClick={submit}>Save draft invoice</Button></div>
    </div>
  );
}

// --- supplier payment -------------------------------------------------------

function PaymentForm() {
  const { mutation, errors, setErrors } = useCreate("payments");
  const [supplier, setSupplier] = useState("");
  const [date, setDate] = useState(today());
  const [amount, setAmount] = useState("");
  const [method, setMethod] = useState("bank_transfer");
  const [bank, setBank] = useState("");
  const [reference, setReference] = useState("");
  const [cheque, setCheque] = useState("");
  const [chequeDate, setChequeDate] = useState("");
  const [alloc, setAlloc] = useState<Record<string, string>>({});

  const invoices = useQuery({
    queryKey: ["purchasing", "invoices", "payable", supplier],
    queryFn: () => api.get<ApiList<PurchasingDocument>>(kinds.invoices.path, { query: { per_page: 100, sort: "due_date", filter: { supplier_id: supplier } } }).then((r) => r.data.filter((i) => i.status === "posted" || i.status === "partially_paid")),
    enabled: supplier !== "",
  });

  const allocated = sumAmounts(Object.values(alloc).filter(isDecimal));
  const over = isDecimal(amount) && toUnits(allocated) > toUnits(amount);
  const valid = supplier && isDecimal(amount) && toUnits(amount) > BigInt(0) && !over && Object.values(alloc).every((v) => v === "" || isDecimal(v)) && (method !== "cheque" || cheque.trim());

  const submit = () => {
    setErrors({});
    mutation.mutate({
      supplier_id: supplier,
      payment_date: date,
      amount,
      method,
      bank_account_reference: bank || null,
      transaction_reference: reference || null,
      cheque_number: method === "cheque" ? cheque : null,
      cheque_date: method === "cheque" ? chequeDate || date : null,
      allocations: Object.entries(alloc).filter(([, v]) => isDecimal(v) && toUnits(v) > BigInt(0)).map(([invoice_id, v]) => ({ invoice_id, amount: v })),
    });
  };

  return (
    <div className="space-y-6">
      <Card>
        <CardHeader title="Payment" description="Whatever is not allocated to an invoice stays on the payment as an advance." />
        <div className="grid gap-4 p-5 sm:grid-cols-2">
          <LField label="Supplier" required><SupplierSelect value={supplier} onChange={(id) => { setSupplier(id); setAlloc({}); }} /></LField>
          <LField label="Payment date" required><Input type="date" value={date} onChange={(e) => setDate(e.target.value)} /></LField>
          <LField label="Amount" required><Input inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} /></LField>
          <LField label="Method" required>
            <Select aria-label="Method" value={method} onChange={(e) => setMethod(e.target.value)}>
              <option value="bank_transfer">Bank transfer</option><option value="cash">Cash</option><option value="cheque">Cheque</option>
              <option value="bank_deposit">Bank deposit</option><option value="other">Other</option>
            </Select>
          </LField>
          <LField label="Bank account"><Input value={bank} maxLength={100} onChange={(e) => setBank(e.target.value)} /></LField>
          <LField label="Transaction reference"><Input value={reference} maxLength={100} onChange={(e) => setReference(e.target.value)} /></LField>
          {method === "cheque" && <LField label="Cheque number" required><Input value={cheque} maxLength={50} onChange={(e) => setCheque(e.target.value)} /></LField>}
          {method === "cheque" && <LField label="Cheque date"><Input type="date" value={chequeDate} onChange={(e) => setChequeDate(e.target.value)} /></LField>}
        </div>
      </Card>
      {supplier && (
        <Card>
          <CardHeader title="Allocate to invoices" description={`Allocated ${formatAmount(allocated)} of ${isDecimal(amount) ? formatAmount(amount) : "—"}`} />
          {invoices.data && invoices.data.length === 0 && <p className="px-5 py-4 text-sm text-muted">This supplier has no payable invoices. The full amount will be an advance.</p>}
          <div className="divide-y divide-border">
            {invoices.data?.map((i) => (
              <div key={i.id} className="grid items-end gap-3 p-5 md:grid-cols-12">
                <div className="md:col-span-8"><p className="text-sm font-medium">{i.internal_reference} · {i.invoice_number}</p><p className="text-xs text-muted">Due {i.due_date} · outstanding {formatAmount(i.outstanding?.amount ?? "0")}</p></div>
                <LField label="Allocate" className="md:col-span-4"><Input inputMode="decimal" value={alloc[i.id] ?? ""} onChange={(e) => setAlloc((c) => ({ ...c, [i.id]: e.target.value }))} /></LField>
              </div>
            ))}
          </div>
          {over && <p className="border-t border-border px-5 py-3 text-sm text-danger" role="alert">Allocations exceed the payment amount.</p>}
        </Card>
      )}
      <ErrorSummary errors={errors} />
      <div className="flex justify-end"><Button disabled={!valid} loading={mutation.isPending} onClick={submit}>Save draft payment</Button></div>
    </div>
  );
}

// --- supplier credit note ---------------------------------------------------

interface CreditLine { description: string; quantity: string; unit_price: string; tax_rate: string }
const emptyCreditLine = (): CreditLine => ({ description: "", quantity: "1", unit_price: "", tax_rate: "" });

function CreditNoteForm() {
  const { mutation, errors, setErrors } = useCreate("credit-notes");
  const [supplier, setSupplier] = useState("");
  const [invoiceId, setInvoiceId] = useState("");
  const [number, setNumber] = useState("");
  const [reason, setReason] = useState("price_correction");
  const [date, setDate] = useState(today());
  const [lines, setLines] = useState<CreditLine[]>([emptyCreditLine()]);

  const invoices = useQuery({
    queryKey: ["purchasing", "invoices", "creditable", supplier],
    queryFn: () => api.get<ApiList<PurchasingDocument>>(kinds.invoices.path, { query: { per_page: 100, filter: { supplier_id: supplier } } }).then((r) => r.data.filter((i) => ["posted", "partially_paid", "fully_paid"].includes(i.status))),
    enabled: supplier !== "",
  });
  const update = (index: number, patch: Partial<CreditLine>) => setLines((c) => c.map((l, i) => (i === index ? { ...l, ...patch } : l)));
  const amounts = lines.map((l) => lineAmounts({ quantity: l.quantity, unit_price: l.unit_price, tax_rate: l.tax_rate }));
  const valid = supplier && number.trim() && lines.every((l) => l.description.trim() && isDecimal(l.quantity) && isDecimal(l.unit_price));

  const submit = () => {
    setErrors({});
    mutation.mutate({
      supplier_id: supplier,
      supplier_invoice_id: invoiceId || null,
      credit_note_number: number.trim(),
      reason_type: reason,
      credit_date: date,
      lines: lines.map((l) => ({ description: l.description, quantity: l.quantity, unit_price: l.unit_price, tax_rate: l.tax_rate || undefined })),
    });
  };

  return (
    <div className="space-y-6">
      <Card>
        <CardHeader title="Credit note" description="A credit note linked to an invoice reduces what is owed on it once posted." />
        <div className="grid gap-4 p-5 sm:grid-cols-2">
          <LField label="Supplier" required><SupplierSelect value={supplier} onChange={(id) => { setSupplier(id); setInvoiceId(""); }} /></LField>
          <LField label="Invoice (optional)">
            <Select aria-label="Invoice" value={invoiceId} disabled={!supplier} onChange={(e) => setInvoiceId(e.target.value)}>
              <option value="">Not linked to an invoice</option>
              {invoices.data?.map((i) => <option key={i.id} value={i.id}>{i.internal_reference} · {i.invoice_number}</option>)}
            </Select>
          </LField>
          <LField label="Supplier credit note number" required><Input value={number} maxLength={100} onChange={(e) => setNumber(e.target.value)} /></LField>
          <LField label="Credit date" required><Input type="date" value={date} onChange={(e) => setDate(e.target.value)} /></LField>
          <LField label="Reason" required>
            <Select aria-label="Reason" value={reason} onChange={(e) => setReason(e.target.value)}>
              <option value="price_correction">Price correction</option><option value="quantity_correction">Quantity correction</option>
              <option value="supplier_discount">Supplier discount</option><option value="invoice_correction">Invoice correction</option>
            </Select>
          </LField>
        </div>
      </Card>
      <Card>
        <CardHeader title="Lines" actions={<Button variant="secondary" icon={<Plus className="size-4" />} onClick={() => setLines((c) => [...c, emptyCreditLine()])}>Add line</Button>} />
        <div className="divide-y divide-border">
          {lines.map((l, i) => (
            <div key={i} className="grid gap-3 p-5 md:grid-cols-12">
              <LField label="Description" className="md:col-span-5"><Textarea rows={1} value={l.description} maxLength={255} onChange={(e) => update(i, { description: e.target.value })} /></LField>
              <LField label="Quantity" className="md:col-span-2"><Input inputMode="decimal" value={l.quantity} onChange={(e) => update(i, { quantity: e.target.value })} /></LField>
              <LField label="Unit price" className="md:col-span-2"><Input inputMode="decimal" value={l.unit_price} onChange={(e) => update(i, { unit_price: e.target.value })} /></LField>
              <LField label="Tax %" className="md:col-span-1"><Input inputMode="decimal" value={l.tax_rate} onChange={(e) => update(i, { tax_rate: e.target.value })} /></LField>
              <div className="flex items-end justify-between md:col-span-2">
                <span className="tabular-nums text-sm">{formatAmount(amounts[i]?.total ?? "0")}</span>
                {lines.length > 1 && <Button variant="ghost" size="sm" aria-label="Remove line" icon={<Trash2 className="size-4" />} onClick={() => setLines((c) => c.filter((_, n) => n !== i))} />}
              </div>
            </div>
          ))}
        </div>
        <p className="border-t border-border px-5 py-3 text-right text-sm font-medium">Total (estimate): {formatAmount(sumAmounts(amounts.map((a) => a.total)))}</p>
      </Card>
      <ErrorSummary errors={errors} />
      <div className="flex justify-end"><Button disabled={!valid} loading={mutation.isPending} onClick={submit}>Save draft credit note</Button></div>
    </div>
  );
}

/** Create screen for one kind of purchasing document (always saves a draft). */
export function PurchasingCreateView({ kind }: { kind: PurchasingKind }) {
  const config = kinds[kind];
  return (
    <RequirePermission anyOf={[config.create]}>
      <PageHeader title={`New ${config.singular}`} description="The document is saved as a draft. Approval and posting are separate steps." />
      {kind === "orders" && <OrderForm />}
      {kind === "receipts" && <ReceiptForm />}
      {kind === "invoices" && <InvoiceForm />}
      {kind === "payments" && <PaymentForm />}
      {kind === "credit-notes" && <CreditNoteForm />}
    </RequirePermission>
  );
}
