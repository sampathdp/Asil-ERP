"use client";

import { useMutation, useQueries, useQuery } from "@tanstack/react-query";
import { useRouter, useSearchParams } from "next/navigation";
import { useState } from "react";
import { toast } from "sonner";
import { RequirePermission } from "@/components/layout/require-permission";
import { LField } from "@/components/purchasing/purchasing-bits";
import { Button } from "@/components/ui/button";
import { Input, Textarea } from "@/components/ui/form-controls";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { api, isApiError } from "@/lib/api/client";
import type { ApiItem, ApiList } from "@/lib/api/types";
import { errorMessage } from "@/lib/forms";
import { formatQuantity } from "@/lib/money";
import { isDecimal, fromUnits, toUnits } from "@/lib/purchasing";
import { type SalesKind, salesKinds } from "@/lib/sales";
import type { SalesDocument } from "@/lib/sales-types";

const today = () => new Date().toISOString().slice(0, 10);
const qty = (v: string | undefined) => formatQuantity(v ?? "0");

type FulfilmentKind = Extract<SalesKind, "picks" | "dispatches" | "invoices">;

function useCreateMutation(kind: FulfilmentKind, setErrors: (e: Record<string, string[]>) => void) {
  const router = useRouter();
  return useMutation({
    mutationFn: (body: unknown) => api.post<ApiItem<SalesDocument>>(salesKinds[kind].path, body),
    onSuccess: (response) => {
      toast.success(response.message ?? "Saved.");
      router.push(`/sales/${kind}/${response.data.id}`);
    },
    onError: (error) => {
      if (isApiError(error) && error.status === 422) setErrors(error.errors);
      else toast.error(errorMessage(error));
    },
  });
}

function Errors({ errors }: { errors: Record<string, string[]> }) {
  const entries = Object.entries(errors);
  if (entries.length === 0) return null;
  return (
    <ul className="rounded-control border border-danger/30 bg-danger-soft p-3 text-sm text-danger" role="alert">
      {entries.map(([field, messages]) => <li key={field}>{messages[0]}</li>)}
    </ul>
  );
}

function PickForm({ order }: { order: SalesDocument }) {
  const [notes, setNotes] = useState("");
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const mutation = useCreateMutation("picks", setErrors);
  return (
    <div className="space-y-6">
      <Card>
        <CardHeader title="Lines to pick" description="Everything reserved and not yet on an open pick list is added. Picking moves no stock." />
        <ul className="divide-y divide-border text-sm">
          {order.lines?.filter((l) => l.quantity_reserved && toUnits(l.quantity_reserved) > BigInt(0)).map((l) => (
            <li key={l.id} className="flex justify-between px-5 py-2"><span><span className="font-mono text-xs">{l.product.part_number}</span> {l.product.description}</span><span className="tabular-nums">{qty(l.quantity_reserved)} reserved</span></li>
          ))}
        </ul>
      </Card>
      <LField label="Notes"><Textarea value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={2000} /></LField>
      <Errors errors={errors} />
      <div className="flex justify-end"><Button loading={mutation.isPending} onClick={() => { setErrors({}); mutation.mutate({ sales_order_id: order.id, notes: notes || null }); }}>Create pick list</Button></div>
    </div>
  );
}

function DispatchForm({ order }: { order: SalesDocument }) {
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const mutation = useCreateMutation("dispatches", setErrors);
  const [header, setHeader] = useState({ dispatch_date: today(), transport_method: "", vehicle_number: "", driver_name: "", delivery_reference: "", delivery_address: order.delivery_address ?? "", notes: "" });
  const lines = (order.lines ?? []).filter((l) => toUnits(l.quantity_reserved ?? "0") > BigInt(0));
  const [quantities, setQuantities] = useState<Record<string, string>>(() => Object.fromEntries(lines.map((l) => [l.id, formatQuantity(l.quantity_reserved ?? "0")])));
  const chosen = lines.filter((l) => isDecimal(quantities[l.id] ?? "") && toUnits(quantities[l.id] ?? "0") > BigInt(0));
  const over = lines.some((l) => toUnits(quantities[l.id] || "0") > toUnits(l.quantity_reserved ?? "0"));
  const set = (key: keyof typeof header) => (e: { target: { value: string } }) => setHeader((h) => ({ ...h, [key]: e.target.value }));

  return (
    <div className="space-y-6">
      <Card>
        <CardHeader title="Delivery" />
        <div className="grid gap-4 p-5 sm:grid-cols-2">
          <LField label="Dispatch date" required><Input type="date" value={header.dispatch_date} onChange={set("dispatch_date")} /></LField>
          <LField label="Transport method"><Input value={header.transport_method} maxLength={100} onChange={set("transport_method")} /></LField>
          <LField label="Vehicle number"><Input value={header.vehicle_number} maxLength={50} onChange={set("vehicle_number")} /></LField>
          <LField label="Driver"><Input value={header.driver_name} maxLength={150} onChange={set("driver_name")} /></LField>
          <LField label="Delivery reference"><Input value={header.delivery_reference} maxLength={100} onChange={set("delivery_reference")} /></LField>
          <LField label="Delivery address"><Input value={header.delivery_address} maxLength={500} onChange={set("delivery_address")} /></LField>
          <LField label="Notes" className="sm:col-span-2"><Textarea value={header.notes} maxLength={2000} onChange={set("notes")} /></LField>
        </div>
      </Card>
      <Card>
        <CardHeader title="Quantities" description="Only reserved stock can be dispatched. Posting the dispatch moves the stock." />
        {lines.length === 0 ? (
          <p className="px-5 py-4 text-sm text-muted">Nothing is reserved on this order. Reserve stock first.</p>
        ) : (
          <div className="divide-y divide-border">
            {lines.map((l) => (
              <div key={l.id} className="grid items-end gap-3 p-5 md:grid-cols-12">
                <p className="text-sm md:col-span-7"><span className="font-mono text-xs">{l.product.part_number}</span> {l.product.description}</p>
                <p className="text-sm tabular-nums text-muted md:col-span-2">{qty(l.quantity_reserved)} reserved</p>
                <LField label="Dispatch" className="md:col-span-3"><Input inputMode="decimal" value={quantities[l.id] ?? ""} onChange={(e) => setQuantities((q) => ({ ...q, [l.id]: e.target.value }))} /></LField>
              </div>
            ))}
          </div>
        )}
      </Card>
      <Errors errors={errors} />
      <div className="flex justify-end">
        <Button
          disabled={chosen.length === 0 || over}
          loading={mutation.isPending}
          onClick={() => {
            setErrors({});
            mutation.mutate({
              sales_order_id: order.id,
              ...Object.fromEntries(Object.entries(header).map(([k, v]) => [k, v === "" ? null : v])),
              dispatch_date: header.dispatch_date,
              lines: chosen.map((l) => ({ order_line_id: l.id, quantity: quantities[l.id] })),
            });
          }}
        >
          Save draft dispatch
        </Button>
      </div>
    </div>
  );
}

function InvoiceForm({ order }: { order: SalesDocument }) {
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const mutation = useCreateMutation("invoices", setErrors);
  const [date, setDate] = useState(today());
  const [notes, setNotes] = useState("");
  const [quantities, setQuantities] = useState<Record<string, string>>({});

  const list = useQuery({
    queryKey: ["sales", "dispatches", "for-order", order.id],
    queryFn: () => api.get<ApiList<SalesDocument>>("/sales/dispatches", { query: { per_page: 100, filter: { sales_order_id: order.id, status: "posted" } } }).then((r) => r.data),
  });
  const details = useQueries({
    queries: (list.data ?? []).map((d) => ({
      queryKey: ["sales", "dispatches", "detail", d.id],
      queryFn: () => api.get<ApiItem<SalesDocument>>(`/sales/dispatches/${d.id}`).then((r) => r.data),
    })),
  });
  const rows = details.flatMap((q) => (q.data?.lines ?? []).map((l) => ({ dispatch: q.data as SalesDocument, line: l })));
  const open = rows.map((r) => ({ ...r, left: fromUnits(toUnits(r.line.quantity ?? "0") - toUnits(r.line.quantity_invoiced ?? "0")) })).filter((r) => toUnits(r.left) > BigInt(0));
  const chosen = open.filter((r) => isDecimal(quantities[r.line.id] ?? "") && toUnits(quantities[r.line.id] ?? "0") > BigInt(0));
  const over = open.some((r) => toUnits(quantities[r.line.id] || "0") > toUnits(r.left));

  return (
    <div className="space-y-6">
      <Card>
        <CardHeader title="Invoice" description="Only posted dispatch quantities that have not been invoiced can be billed. Prices and tax come from the order." />
        <div className="grid gap-4 p-5 sm:grid-cols-2">
          <LField label="Invoice date" required><Input type="date" value={date} onChange={(e) => setDate(e.target.value)} /></LField>
          <LField label="Notes"><Input value={notes} maxLength={2000} onChange={(e) => setNotes(e.target.value)} /></LField>
        </div>
      </Card>
      <Card>
        <CardHeader title="Dispatched quantities" />
        {list.isPending || details.some((q) => q.isPending) ? (
          <Spinner label="Loading dispatches" />
        ) : open.length === 0 ? (
          <p className="px-5 py-4 text-sm text-muted">Nothing is left to invoice on this order.</p>
        ) : (
          <div className="divide-y divide-border">
            {open.map(({ dispatch, line, left }) => (
              <div key={line.id} className="grid items-end gap-3 p-5 md:grid-cols-12">
                <p className="text-sm md:col-span-6"><span className="font-mono text-xs">{line.product.part_number}</span> {line.product.description}<span className="ml-2 text-xs text-muted">{dispatch.number}</span></p>
                <p className="text-sm tabular-nums text-muted md:col-span-3">{qty(left)} not invoiced</p>
                <LField label="Invoice" className="md:col-span-3"><Input inputMode="decimal" value={quantities[line.id] ?? ""} onChange={(e) => setQuantities((q) => ({ ...q, [line.id]: e.target.value }))} /></LField>
              </div>
            ))}
          </div>
        )}
      </Card>
      <Errors errors={errors} />
      <div className="flex justify-end">
        <Button
          disabled={chosen.length === 0 || over}
          loading={mutation.isPending}
          onClick={() => {
            setErrors({});
            mutation.mutate({ sales_order_id: order.id, invoice_date: date, notes: notes || null, lines: chosen.map((r) => ({ dispatch_line_id: r.line.id, quantity: quantities[r.line.id] })) });
          }}
        >
          Save draft invoice
        </Button>
      </div>
    </div>
  );
}

/** Creates a pick list, dispatch or invoice from the order given in ?order=. */
export function FulfilmentCreateView({ kind }: { kind: FulfilmentKind }) {
  const config = salesKinds[kind];
  const orderId = useSearchParams().get("order");
  const order = useQuery({
    queryKey: ["sales", "orders", "detail", orderId],
    queryFn: () => api.get<ApiItem<SalesDocument>>(`/sales/orders/${orderId}`).then((r) => r.data),
    enabled: Boolean(orderId),
  });

  return (
    <RequirePermission anyOf={[config.create]}>
      <PageHeader title={`New ${config.singular}`} description={order.data ? `For sales order ${order.data.number}` : "Open an approved sales order and choose this action there."} />
      {!orderId ? (
        <Card className="p-5 text-sm text-muted">Start from an approved sales order.</Card>
      ) : order.isPending ? (
        <Spinner label="Loading order" />
      ) : order.error ? (
        <ErrorState error={order.error} onRetry={() => order.refetch()} />
      ) : kind === "picks" ? (
        <PickForm order={order.data} />
      ) : kind === "dispatches" ? (
        <DispatchForm order={order.data} />
      ) : (
        <InvoiceForm order={order.data} />
      )}
    </RequirePermission>
  );
}
