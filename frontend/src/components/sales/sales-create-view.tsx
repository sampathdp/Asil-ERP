"use client";

import { useMutation, useQuery } from "@tanstack/react-query";
import { Plus, Trash2 } from "lucide-react";
import { useRouter } from "next/navigation";
import { useState } from "react";
import { toast } from "sonner";
import { RequirePermission } from "@/components/layout/require-permission";
import { ProductPicker, type PickedProduct } from "@/components/master-data/product-picker";
import { LField } from "@/components/purchasing/purchasing-bits";
import { CustomerSelect } from "@/components/sales/sales-bits";
import { Button } from "@/components/ui/button";
import { Input, Select, Textarea } from "@/components/ui/form-controls";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { api, isApiError } from "@/lib/api/client";
import type { ApiItem } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { errorMessage } from "@/lib/forms";
import { useWarehouseOptions } from "@/lib/hooks/use-options";
import { formatAmount } from "@/lib/money";
import { Permission } from "@/lib/permissions";
import { isDecimal } from "@/lib/purchasing";
import { type SalesKind, salesKinds } from "@/lib/sales";
import type { SalesDocument } from "@/lib/sales-types";

const today = () => new Date().toISOString().slice(0, 10);
const addDays = (days: number) => new Date(Date.now() + days * 86_400_000).toISOString().slice(0, 10);

interface Line {
  product: PickedProduct | null;
  quantity: string;
  unit_price: string;
  override_reason: string;
}
const emptyLine = (): Line => ({ product: null, quantity: "", unit_price: "", override_reason: "" });

interface PriceRow { product_id: string; unit_price: string | null; price_set: boolean }

/** Shared form for quotations and sales orders (they carry the same commercial fields). */
function TradeForm({ kind }: { kind: "quotations" | "orders" }) {
  const config = salesKinds[kind];
  const router = useRouter();
  const { can } = useAuth();
  const warehouses = useWarehouseOptions();
  const mayOverride = can(Permission.SalesOrdersOverridePrice);
  const mayViewPrices = can(Permission.SalesOrdersViewPrices);

  const [customer, setCustomer] = useState("");
  const [address, setAddress] = useState("");
  const [warehouse, setWarehouse] = useState("");
  const [channel, setChannel] = useState("wholesale");
  const [terms, setTerms] = useState("credit");
  const [date, setDate] = useState(today());
  const [second, setSecond] = useState(kind === "orders" ? "" : addDays(30));
  const [reference, setReference] = useState("");
  const [notes, setNotes] = useState("");
  const [lines, setLines] = useState<Line[]>([emptyLine()]);
  const [errors, setErrors] = useState<Record<string, string[]>>({});

  const retail = channel === "retail";
  const effectiveTerms = retail ? "cash" : terms;
  const ids = lines.flatMap((l) => (l.product ? [l.product.id] : []));
  const prices = useQuery({
    queryKey: ["sales", "pricing", channel, effectiveTerms, ids.join(",")],
    queryFn: () =>
      api.get<{ data: { prices: PriceRow[] } }>("/sales/pricing", { query: { sales_channel: channel, payment_terms: effectiveTerms, product_ids: Object.fromEntries(ids.map((id, n) => [String(n), id])) } }).then((r) => r.data.prices),
    enabled: ids.length > 0 && mayViewPrices,
  });
  const listPrice = (line: Line) => prices.data?.find((p) => p.product_id === line.product?.id);

  const update = (index: number, patch: Partial<Line>) => setLines((current) => current.map((l, i) => (i === index ? { ...l, ...patch } : l)));

  const mutation = useMutation({
    mutationFn: (body: unknown) => api.post<ApiItem<SalesDocument>>(config.path, body),
    onSuccess: (response) => {
      toast.success(response.message ?? "Saved.");
      router.push(`/sales/${kind}/${response.data.id}`);
    },
    onError: (error) => {
      if (isApiError(error) && error.status === 422) setErrors(error.errors);
      else toast.error(errorMessage(error));
    },
  });

  const valid = customer && warehouse && lines.every((l) => l.product && isDecimal(l.quantity) && (l.unit_price === "" || (isDecimal(l.unit_price) && l.override_reason.trim().length >= 3)));

  const submit = () => {
    setErrors({});
    mutation.mutate({
      customer_id: customer,
      warehouse_id: warehouse,
      sales_channel: channel,
      payment_terms: effectiveTerms,
      delivery_address: address || null,
      notes: notes || null,
      ...(kind === "orders"
        ? { order_date: date, required_date: second || null, customer_reference: reference || null }
        : { quotation_date: date, valid_until: second || null }),
      lines: lines.map((l) => ({
        product_id: l.product?.id,
        quantity: l.quantity,
        ...(l.unit_price !== "" ? { unit_price: l.unit_price, override_reason: l.override_reason } : {}),
      })),
    });
  };

  const errorEntries = Object.entries(errors);

  return (
    <div className="space-y-6">
      <Card>
        <CardHeader title={kind === "orders" ? "Order" : "Quotation"} description="Prices come from the price list for the channel and terms. Tax is not calculated." />
        <div className="grid gap-4 p-5 sm:grid-cols-2">
          <LField label="Customer" required>
            <CustomerSelect value={customer} onChange={(c) => { setCustomer(c?.id ?? ""); setAddress(c?.delivery_address ?? ""); }} />
          </LField>
          <LField label="Warehouse" required>
            <Select aria-label="Warehouse" value={warehouse} onChange={(e) => setWarehouse(e.target.value)}>
              <option value="">Select a warehouse</option>
              {warehouses.data?.map((w) => <option key={w.id} value={w.id}>{w.name}</option>)}
            </Select>
          </LField>
          <LField label="Sales channel" required>
            <Select aria-label="Sales channel" value={channel} onChange={(e) => setChannel(e.target.value)}>
              <option value="wholesale">Wholesale</option>
              <option value="retail">Retail</option>
            </Select>
          </LField>
          <LField label="Payment terms" required hint={retail ? "Retail sales are cash only." : undefined}>
            <Select aria-label="Payment terms" value={effectiveTerms} disabled={retail} onChange={(e) => setTerms(e.target.value)}>
              <option value="credit">Credit</option>
              <option value="cash">Cash</option>
            </Select>
          </LField>
          <LField label={kind === "orders" ? "Order date" : "Quotation date"} required><Input type="date" value={date} onChange={(e) => setDate(e.target.value)} /></LField>
          <LField label={kind === "orders" ? "Required by" : "Valid until"}><Input type="date" value={second} onChange={(e) => setSecond(e.target.value)} /></LField>
          {kind === "orders" && <LField label="Customer reference / PO number"><Input value={reference} maxLength={100} onChange={(e) => setReference(e.target.value)} /></LField>}
          <LField label="Delivery address" className="sm:col-span-2"><Input value={address} maxLength={500} onChange={(e) => setAddress(e.target.value)} /></LField>
          <LField label="Notes" className="sm:col-span-2"><Textarea value={notes} maxLength={2000} onChange={(e) => setNotes(e.target.value)} /></LField>
        </div>
      </Card>

      <Card>
        <CardHeader title="Lines" actions={<Button variant="secondary" icon={<Plus className="size-4" />} onClick={() => setLines((c) => [...c, emptyLine()])}>Add line</Button>} />
        <div className="divide-y divide-border">
          {lines.map((l, i) => {
            const list = listPrice(l);
            return (
              <div key={i} className="grid gap-3 p-5 md:grid-cols-12">
                <div className="md:col-span-5"><ProductPicker value={l.product} onChange={(product) => update(i, { product })} /></div>
                <LField label="Quantity" className="md:col-span-2"><Input inputMode="decimal" value={l.quantity} onChange={(e) => update(i, { quantity: e.target.value })} /></LField>
                {mayViewPrices && (
                  <div className="text-sm md:col-span-2">
                    <p className="text-xs text-muted">List price</p>
                    <p className="tabular-nums">{list ? (list.price_set && list.unit_price ? formatAmount(list.unit_price) : "No price set") : "—"}</p>
                  </div>
                )}
                {mayOverride ? (
                  <div className="grid gap-2 md:col-span-3">
                    <LField label="Override price"><Input inputMode="decimal" value={l.unit_price} placeholder="Leave empty to use the list price" onChange={(e) => update(i, { unit_price: e.target.value })} /></LField>
                    {l.unit_price !== "" && <LField label="Reason (required)"><Input value={l.override_reason} maxLength={500} onChange={(e) => update(i, { override_reason: e.target.value })} /></LField>}
                  </div>
                ) : <div className="md:col-span-3" />}
                {lines.length > 1 && (
                  <div className="md:col-span-12 md:text-right">
                    <Button variant="ghost" size="sm" aria-label="Remove line" icon={<Trash2 className="size-4" />} onClick={() => setLines((c) => c.filter((_, n) => n !== i))}>Remove</Button>
                  </div>
                )}
              </div>
            );
          })}
        </div>
      </Card>

      {errorEntries.length > 0 && (
        <ul className="rounded-control border border-danger/30 bg-danger-soft p-3 text-sm text-danger" role="alert">
          {errorEntries.map(([field, messages]) => <li key={field}>{messages[0]}</li>)}
        </ul>
      )}
      <div className="flex justify-end"><Button disabled={!valid} loading={mutation.isPending} onClick={submit}>Save draft {config.singular}</Button></div>
    </div>
  );
}

export function SalesCreateView({ kind }: { kind: "quotations" | "orders" }) {
  const config = salesKinds[kind as SalesKind];
  return (
    <RequirePermission anyOf={[config.create]}>
      <PageHeader title={`New ${config.singular}`} description="Saved as a draft. Submit it for approval from the document page." />
      <TradeForm kind={kind} />
    </RequirePermission>
  );
}
