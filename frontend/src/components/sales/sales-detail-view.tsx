"use client";

import { useQuery } from "@tanstack/react-query";
import { Printer } from "lucide-react";
import Link from "next/link";
import { RequirePermission } from "@/components/layout/require-permission";
import { DetailList } from "@/components/master-data/detail-list";
import { SalesMoney, SalesStatusBadge } from "@/components/sales/sales-bits";
import { SalesWorkflowActions } from "@/components/sales/sales-workflow-actions";
import { Button } from "@/components/ui/button";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiItem, ApiList } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { formatQuantity } from "@/lib/money";
import { Permission } from "@/lib/permissions";
import { humanize } from "@/lib/purchasing";
import { type SalesKind, channelLabels, creditCheckLabels, salesKinds, termsLabels } from "@/lib/sales";
import type { SalesDocument, SalesHistoryEntry, SalesLine } from "@/lib/sales-types";

const qty = (value: string | undefined) => (value === undefined ? "—" : formatQuantity(value));

function summary(kind: SalesKind, d: SalesDocument): { label: string; value: React.ReactNode }[] {
  const status = { label: "Status", value: <SalesStatusBadge status={d.status} label={d.status_label} /> };
  const customer = { label: "Customer", value: d.customer ? `${d.customer.code} · ${d.customer.name}` : (d.order?.customer ?? "—") };
  const order = { label: "Sales order", value: d.order ? <Link className="hover:underline" href={`/sales/orders/${d.order.id}`}>{d.order.number}</Link> : "—" };
  switch (kind) {
    case "quotations":
      return [
        customer, status,
        { label: "Quotation date", value: d.quotation_date },
        { label: "Valid until", value: d.valid_until },
        { label: "Channel / terms", value: `${channelLabels[d.sales_channel ?? ""] ?? d.sales_channel} · ${termsLabels[d.payment_terms ?? ""] ?? d.payment_terms}` },
        { label: "Warehouse", value: d.warehouse?.name ?? "—" },
        { label: "Total", value: <SalesMoney value={d.total} /> },
        { label: "Sales order", value: d.sales_order ? <Link className="hover:underline" href={`/sales/orders/${d.sales_order.id}`}>{d.sales_order.number}</Link> : "—" },
        { label: "Revision", value: d.revision_no ?? 0 },
      ];
    case "orders":
      return [
        customer, status,
        { label: "Order date", value: d.order_date },
        { label: "Required by", value: d.required_date ?? "—" },
        { label: "Channel / terms", value: `${channelLabels[d.sales_channel ?? ""] ?? d.sales_channel} · ${termsLabels[d.payment_terms ?? ""] ?? d.payment_terms}` },
        { label: "Warehouse", value: d.warehouse?.name ?? "—" },
        { label: "Representative", value: d.sales_representative?.name ?? "—" },
        { label: "Customer reference", value: d.customer_reference ?? "—" },
        { label: "Delivery address", value: d.delivery_address ?? "—" },
        { label: "Total", value: <SalesMoney value={d.total} /> },
        { label: "Credit check", value: d.credit_check ? (creditCheckLabels[d.credit_check] ?? humanize(d.credit_check)) : "—" },
        { label: "Revision", value: d.revision_no ?? 0 },
      ];
    case "picks":
      return [order, customer, status, { label: "Warehouse", value: d.warehouse?.name ?? "—" }];
    case "dispatches":
      return [
        order, customer, status,
        { label: "Dispatch date", value: d.dispatch_date },
        { label: "Warehouse", value: d.warehouse?.name ?? "—" },
        { label: "Transport", value: d.transport_method ?? "—" },
        { label: "Vehicle", value: d.vehicle_number ?? "—" },
        { label: "Driver", value: d.driver_name ?? "—" },
        { label: "Delivery reference", value: d.delivery_reference ?? "—" },
        { label: "Delivery address", value: d.delivery_address ?? "—" },
        { label: "Stock posting", value: d.posting?.reference_number ?? "Not posted" },
      ];
    case "invoices":
      return [
        order, customer, status,
        { label: "Invoice date", value: d.invoice_date },
        { label: "Payment terms", value: `${termsLabels[d.payment_terms ?? ""] ?? d.payment_terms}${d.credit_period_days ? ` (${d.credit_period_days} days)` : ""}` },
        { label: "Due date", value: d.due_date ?? "—" },
        { label: "Subtotal", value: <SalesMoney value={d.subtotal} /> },
        { label: "Tax", value: <SalesMoney value={d.tax_total} /> },
        { label: "Total", value: <SalesMoney value={d.total} /> },
        { label: "Receivables posting", value: <SalesStatusBadge status={d.financial_posting_status ?? "pending_ar_integration"} label={d.financial_posting_status === "pending_ar_integration" ? "Pending Accounts Receivable (Stage 2.8)" : undefined} /> },
      ];
  }
}

function LinesTable({ kind, lines }: { kind: SalesKind; lines: SalesLine[] }) {
  const th = "px-4 py-2 text-right";
  return (
    <div className="overflow-x-auto">
      <table className="w-full text-sm">
        <thead className="border-b border-border text-left text-xs uppercase text-muted">
          <tr>
            <th className="px-4 py-2">#</th>
            <th className="px-4 py-2">Item</th>
            {kind === "orders" && <><th className={th}>Ordered</th><th className={th}>Reserved</th><th className={th}>Dispatched</th><th className={th}>Invoiced</th></>}
            {kind === "picks" && <><th className={th}>Reserved</th><th className={th}>To pick</th><th className={th}>Picked</th><th className={th}>Short</th></>}
            {(kind === "quotations" || kind === "dispatches" || kind === "invoices") && <th className={th}>Qty</th>}
            {kind === "dispatches" && <th className={th}>Invoiced</th>}
            {(kind === "quotations" || kind === "orders" || kind === "invoices") && <><th className={th}>Unit price</th><th className={th}>Total</th></>}
            {kind === "dispatches" && <th className={th}>Unit cost</th>}
          </tr>
        </thead>
        <tbody className="divide-y divide-border">
          {lines.map((l) => (
            <tr key={l.id}>
              <td className="px-4 py-2 text-muted">{l.line_no}</td>
              <td className="px-4 py-2">
                <span className="font-mono text-xs">{l.product.part_number}</span> {l.product.description}
                {l.price_overridden && <span className="ml-2 text-xs text-warning" title={l.override_reason ?? undefined}>price overridden</span>}
                {l.dispatch_number && <span className="ml-2 text-xs text-muted">{l.dispatch_number}</span>}
              </td>
              {kind === "orders" && <>
                <td className={`${th} tabular-nums`}>{qty(l.quantity_requested)}</td>
                <td className={`${th} tabular-nums`}>{qty(l.quantity_reserved)}</td>
                <td className={`${th} tabular-nums`}>{qty(l.quantity_dispatched)}</td>
                <td className={`${th} tabular-nums`}>{qty(l.quantity_invoiced)}</td>
              </>}
              {kind === "picks" && <>
                <td className={`${th} tabular-nums`}>{qty(l.quantity_reserved)}</td>
                <td className={`${th} tabular-nums`}>{qty(l.quantity_to_pick)}</td>
                <td className={`${th} tabular-nums`}>{qty(l.quantity_picked)}</td>
                <td className={`${th} tabular-nums`}>{qty(l.quantity_short)}</td>
              </>}
              {(kind === "quotations" || kind === "dispatches" || kind === "invoices") && <td className={`${th} tabular-nums`}>{qty(l.quantity)}</td>}
              {kind === "dispatches" && <td className={`${th} tabular-nums`}>{qty(l.quantity_invoiced)}</td>}
              {(kind === "quotations" || kind === "orders" || kind === "invoices") && <>
                <td className={th}><SalesMoney value={l.unit_price} /></td>
                <td className={th}><SalesMoney value={l.line_total} /></td>
              </>}
              {kind === "dispatches" && <td className={th}><SalesMoney value={l.unit_cost} /></td>}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

/** What can be created from an approved order, shown on the order itself. */
function OrderNextSteps({ doc }: { doc: SalesDocument }) {
  const { can } = useAuth();
  const live = ["approved", "partially_reserved", "reserved", "picking", "partially_dispatched"].includes(doc.status);
  const invoicable = ["partially_dispatched", "dispatched", "partially_invoiced"].includes(doc.status);
  const steps = [
    live && can(Permission.SalesPickingCreate) && { label: "Create pick list", href: `/sales/picks/create?order=${doc.id}` },
    live && can(Permission.SalesDispatchesCreate) && { label: "Create dispatch", href: `/sales/dispatches/create?order=${doc.id}` },
    invoicable && can(Permission.SalesInvoicesCreate) && { label: "Create invoice", href: `/sales/invoices/create?order=${doc.id}` },
  ].filter((s): s is { label: string; href: string } => Boolean(s));
  if (steps.length === 0) return null;
  return (
    <>
      {steps.map((s) => <Link key={s.href} href={s.href}><Button variant="secondary">{s.label}</Button></Link>)}
    </>
  );
}

/** One sales document: summary, lines, history and workflow buttons. The invoice view prints cleanly. */
export function SalesDetailView({ kind, id }: { kind: SalesKind; id: string }) {
  const config = salesKinds[kind];
  const doc = useQuery({
    queryKey: ["sales", kind, "detail", id],
    queryFn: () => api.get<ApiItem<SalesDocument>>(`${config.path}/${id}`).then((r) => r.data),
  });
  const history = useQuery({
    queryKey: ["sales", kind, "history", id, doc.data?.status],
    queryFn: () => api.get<ApiList<SalesHistoryEntry>>(`${config.path}/${id}/approvals`).then((r) => r.data),
    enabled: doc.isSuccess,
  });

  return (
    <RequirePermission anyOf={[config.view]}>
      {doc.isPending ? (
        <Spinner label="Loading document" />
      ) : doc.error ? (
        <ErrorState error={doc.error} onRetry={() => doc.refetch()} />
      ) : (
        <>
          <PageHeader
            title={doc.data.number}
            description={config.title}
            actions={
              <div className="flex flex-wrap gap-2 print:hidden">
                {kind === "orders" && <OrderNextSteps doc={doc.data} />}
                {kind === "invoices" && <Button variant="secondary" icon={<Printer className="size-4" />} onClick={() => window.print()}>Print</Button>}
                <SalesWorkflowActions kind={kind} doc={doc.data} />
              </div>
            }
          />
          <div className="space-y-6">
            <Card>
              <CardHeader title="Summary" />
              <div className="p-5"><DetailList items={summary(kind, doc.data)} /></div>
              {doc.data.status_reason && <p className="border-t border-border px-5 py-3 text-sm text-muted">Reason: {doc.data.status_reason}</p>}
              {doc.data.credit_override_reason && <p className="border-t border-border px-5 py-3 text-sm text-muted">Credit override: {doc.data.credit_override_reason}</p>}
              {doc.data.notes && <p className="border-t border-border px-5 py-3 text-sm text-muted">Notes: {doc.data.notes}</p>}
            </Card>

            {doc.data.lines && doc.data.lines.length > 0 && (
              <Card>
                <CardHeader title="Lines" />
                <LinesTable kind={kind} lines={doc.data.lines} />
              </Card>
            )}

            <Card className="print:hidden">
              <CardHeader title="History" />
              {history.data && history.data.length > 0 ? (
                <ul className="divide-y divide-border text-sm">
                  {history.data.map((h) => (
                    <li key={h.id} className="px-5 py-2">
                      <span className="font-medium">{humanize(h.action)}</span> by {h.actor?.name ?? "system"} · {new Date(h.created_at).toLocaleString()}
                      {h.reason && <span className="text-muted"> — {h.reason}</span>}
                    </li>
                  ))}
                </ul>
              ) : (
                <p className="px-5 py-4 text-sm text-muted">No history yet.</p>
              )}
            </Card>
          </div>
        </>
      )}
    </RequirePermission>
  );
}
