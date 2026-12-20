"use client";

import { useQuery } from "@tanstack/react-query";
import Link from "next/link";
import { useState } from "react";
import { RequirePermission } from "@/components/layout/require-permission";
import { ReturnsStatusBadge } from "@/components/customer-returns/returns-bits";
import { InspectDialog, ReceiveDialog } from "@/components/customer-returns/return-stock-dialogs";
import { ReturnsWorkflowActions } from "@/components/customer-returns/returns-workflow-actions";
import { DetailList } from "@/components/master-data/detail-list";
import { SalesMoney } from "@/components/sales/sales-bits";
import { Button } from "@/components/ui/button";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiItem, ApiList } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { dispositionLabels, returnsKinds, type ReturnsKind } from "@/lib/customer-returns";
import type { CustomerCreditNote, CustomerReturn } from "@/lib/customer-returns-types";
import { formatQuantity } from "@/lib/money";
import { Permission } from "@/lib/permissions";
import { humanize } from "@/lib/purchasing";
import type { SalesHistoryEntry } from "@/lib/sales-types";

const qty = (v: string | undefined) => (v === undefined ? "—" : formatQuantity(v));
const th = "px-4 py-2 text-right";

function ReturnLines({ doc }: { doc: CustomerReturn }) {
  return (
    <div className="overflow-x-auto">
      <table className="w-full text-sm">
        <thead className="border-b border-border text-left text-xs uppercase text-muted">
          <tr><th className="px-4 py-2">#</th><th className="px-4 py-2">Item</th><th className="px-4 py-2">Reason</th><th className={th}>Requested</th><th className={th}>Received</th><th className={th}>Rejected</th><th className={th}>Credited</th><th className={th}>Unit cost</th></tr>
        </thead>
        <tbody className="divide-y divide-border">
          {(doc.lines ?? []).map((l) => (
            <tr key={l.id}>
              <td className="px-4 py-2 text-muted">{l.line_no}</td>
              <td className="px-4 py-2">
                <span className="font-mono text-xs">{l.product.part_number}</span> {l.product.description}
                {l.warranty_claim && <span className="ml-2 text-xs text-warning">warranty claim</span>}
                {l.supplier_return_reference && <span className="ml-2 text-xs text-muted">supplier ref {l.supplier_return_reference}</span>}
                {l.dispositions.length > 0 && (
                  <ul className="mt-1 text-xs text-muted">
                    {l.dispositions.map((d) => (
                      <li key={d.id}>{dispositionLabels[d.disposition] ?? humanize(d.disposition)} · {qty(d.quantity)}{d.location ? ` → ${d.location.code}` : ""}{d.posted ? " · posted" : ""}</li>
                    ))}
                  </ul>
                )}
              </td>
              <td className="px-4 py-2">{l.reason?.name ?? "—"}</td>
              <td className={`${th} tabular-nums`}>{qty(l.quantity_requested)}</td>
              <td className={`${th} tabular-nums`}>{qty(l.quantity_received)}</td>
              <td className={`${th} tabular-nums`}>{qty(l.quantity_rejected)}</td>
              <td className={`${th} tabular-nums`}>{qty(l.quantity_credited)}</td>
              <td className={th}><SalesMoney value={l.unit_cost} /></td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function NoteLines({ doc }: { doc: CustomerCreditNote }) {
  return (
    <div className="overflow-x-auto">
      <table className="w-full text-sm">
        <thead className="border-b border-border text-left text-xs uppercase text-muted">
          <tr><th className="px-4 py-2">#</th><th className="px-4 py-2">Item</th><th className={th}>Qty</th><th className={th}>Unit price</th><th className={th}>Total</th></tr>
        </thead>
        <tbody className="divide-y divide-border">
          {(doc.lines ?? []).map((l) => (
            <tr key={l.id}>
              <td className="px-4 py-2 text-muted">{l.line_no}</td>
              <td className="px-4 py-2"><span className="font-mono text-xs">{l.product.part_number}</span> {l.product.description}</td>
              <td className={`${th} tabular-nums`}>{qty(l.quantity)}</td>
              <td className={th}><SalesMoney value={l.unit_price} /></td>
              <td className={th}><SalesMoney value={l.line_total} /></td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

/** One return or credit note: summary, lines, history and the actions the user may take now. */
export function ReturnDetailView({ kind, id }: { kind: ReturnsKind; id: string }) {
  const config = returnsKinds[kind];
  const { can } = useAuth();
  const [dialog, setDialog] = useState<"receive" | "inspect" | null>(null);
  const doc = useQuery({
    queryKey: ["customer-returns", kind, "detail", id],
    queryFn: () => api.get<ApiItem<CustomerReturn & CustomerCreditNote>>(`${config.path}/${id}`).then((r) => r.data),
  });
  const history = useQuery({
    queryKey: ["customer-returns", kind, "history", id, doc.data?.status],
    queryFn: () => api.get<ApiList<SalesHistoryEntry>>(`${config.path}/${id}/approvals`).then((r) => r.data),
    enabled: doc.isSuccess,
  });

  const d = doc.data;
  const summary =
    d &&
    (kind === "returns"
      ? [
          { label: "Customer", value: d.customer.name },
          { label: "Status", value: <ReturnsStatusBadge status={d.status} label={d.status_label} /> },
          { label: "Invoice", value: d.invoice ? <Link className="hover:underline" href={`/sales/invoices/${d.invoice.id}`}>{d.invoice.number}</Link> : "—" },
          { label: "Sales order", value: d.order ? <Link className="hover:underline" href={`/sales/orders/${d.order.id}`}>{d.order.number}</Link> : "—" },
          { label: "Warehouse", value: d.warehouse?.name ?? "—" },
          { label: "Return date", value: d.return_date },
          { label: "Requested by", value: d.created_by?.name ?? "—" },
          { label: "Approved by", value: d.approved_by?.name ?? "—" },
          { label: "Inspected by", value: d.inspected_by?.name ?? "—" },
          { label: "Stock adjustment", value: d.stock_adjustment_id ? <Link className="hover:underline" href={`/stock-adjustments/${d.stock_adjustment_id}`}>Draft write-off for scrapped goods</Link> : "—" },
        ]
      : [
          { label: "Customer", value: d.customer.name },
          { label: "Status", value: <ReturnsStatusBadge status={d.status} label={d.status_label} /> },
          { label: "Return", value: d.customer_return ? <Link className="hover:underline" href={`/customer-returns/returns/${d.customer_return.id}`}>{d.customer_return.number}</Link> : "—" },
          { label: "Invoice", value: d.invoice ? <Link className="hover:underline" href={`/sales/invoices/${d.invoice.id}`}>{d.invoice.number}</Link> : "—" },
          { label: "Credit date", value: d.credit_date },
          { label: "Subtotal", value: <SalesMoney value={d.subtotal} /> },
          { label: "Tax", value: <SalesMoney value={d.tax_total} /> },
          { label: "Total", value: <SalesMoney value={d.total} /> },
          { label: "Receivables posting", value: <ReturnsStatusBadge status={d.financial_posting_status} label={d.financial_posting_status === "pending_ar_integration" ? "Pending Accounts Receivable (Stage 2.8). Nothing is refunded or settled." : undefined} /> },
        ]);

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
              <div className="flex flex-wrap gap-2">
                {kind === "returns" && doc.data.status === "approved" && can(Permission.CustomerReturnsReceive) && <Button onClick={() => setDialog("receive")}>Receive goods</Button>}
                {kind === "returns" && ["received", "inspected"].includes(doc.data.status) && can(Permission.CustomerReturnsInspect) && (
                  <Button onClick={() => setDialog("inspect")}>{doc.data.status === "inspected" ? "Re-inspect" : "Inspect goods"}</Button>
                )}
                {kind === "returns" && doc.data.status === "completed" && can(Permission.CustomerCreditNotesCreate) && (
                  <Link href={`/customer-returns/credit-notes/create?return=${doc.data.id}`}><Button variant="secondary">Create credit note</Button></Link>
                )}
                <ReturnsWorkflowActions kind={kind} id={doc.data.id} number={doc.data.number} status={doc.data.status} />
              </div>
            }
          />
          <div className="space-y-6">
            <Card>
              <CardHeader title="Summary" />
              <div className="p-5"><DetailList items={summary ?? []} /></div>
              {doc.data.status_reason && <p className="border-t border-border px-5 py-3 text-sm text-muted">Reason: {doc.data.status_reason}</p>}
              {doc.data.notes && <p className="border-t border-border px-5 py-3 text-sm text-muted">Notes: {doc.data.notes}</p>}
            </Card>
            <Card>
              <CardHeader title="Lines" />
              {kind === "returns" ? <ReturnLines doc={doc.data} /> : <NoteLines doc={doc.data} />}
            </Card>
            <Card>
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
          {dialog === "receive" && <ReceiveDialog doc={doc.data} onClose={() => setDialog(null)} />}
          {dialog === "inspect" && <InspectDialog doc={doc.data} onClose={() => setDialog(null)} />}
        </>
      )}
    </RequirePermission>
  );
}
