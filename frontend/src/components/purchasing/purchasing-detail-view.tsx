"use client";

import { useQuery } from "@tanstack/react-query";
import { MoneyText, StatusBadge } from "@/components/purchasing/purchasing-bits";
import { WorkflowActions } from "@/components/purchasing/workflow-actions";
import { RequirePermission } from "@/components/layout/require-permission";
import { DetailList } from "@/components/master-data/detail-list";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { ErrorState, Spinner } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import type { ApiItem, ApiList } from "@/lib/api/types";
import { formatQuantity } from "@/lib/money";
import { type PurchasingKind, humanize, kinds } from "@/lib/purchasing";
import type { DocumentLine, HistoryEntry, PurchasingDocument } from "@/lib/purchasing-types";

function qty(value: string | undefined): string {
  return value === undefined ? "—" : formatQuantity(value);
}

function summary(kind: PurchasingKind, d: PurchasingDocument): { label: string; value: React.ReactNode }[] {
  const common = [
    { label: "Supplier", value: d.supplier?.name ?? "—" },
    { label: "Status", value: <StatusBadge status={d.status} label={d.status_label} /> },
  ];
  switch (kind) {
    case "orders":
      return [...common, { label: "Order date", value: d.order_date }, { label: "Expected delivery", value: d.expected_delivery_date ?? "—" }, { label: "Warehouse", value: d.warehouse?.name ?? "—" }, { label: "Total", value: <MoneyText value={d.total} /> }];
    case "receipts":
      return [...common, { label: "Purchase order", value: d.purchase_order?.number ?? "—" }, { label: "Received", value: d.received_date }, { label: "Warehouse", value: d.warehouse?.name ?? "—" }];
    case "invoices":
      return [
        ...common,
        { label: "Supplier invoice no.", value: d.invoice_number },
        { label: "Invoice date", value: d.invoice_date },
        { label: "Due date", value: d.due_date },
        { label: "Matching", value: d.match_status ? <StatusBadge status={d.match_status} /> : "—" },
        { label: "Total", value: <MoneyText value={d.total} /> },
        { label: "Settled", value: <MoneyText value={d.amount_settled} /> },
        { label: "Outstanding", value: <MoneyText value={d.outstanding} /> },
      ];
    case "payments":
      return [
        ...common,
        { label: "Payment date", value: d.payment_date },
        { label: "Method", value: d.method_label ?? d.method },
        { label: "Amount", value: <MoneyText value={d.amount} /> },
        { label: "Allocated", value: <MoneyText value={d.allocated_amount} /> },
        { label: "Unallocated (advance)", value: <MoneyText value={d.unallocated_amount} /> },
        { label: "Bank account", value: d.bank_account_reference ?? "—" },
        ...(d.method === "cheque"
          ? [{ label: "Cheque", value: `${d.cheque_number ?? "—"} · ${d.cheque_date ?? "—"}` }, { label: "Cheque status", value: d.cheque_status ? <StatusBadge status={d.cheque_status} /> : "—" }]
          : []),
      ];
    case "credit-notes":
      return [...common, { label: "Supplier credit note no.", value: d.credit_note_number }, { label: "Reason", value: d.reason_label ?? d.reason_type }, { label: "Date", value: d.credit_date }, { label: "Invoice", value: d.invoice?.internal_reference ?? "Not linked" }, { label: "Total", value: <MoneyText value={d.total} /> }];
  }
}

function LinesTable({ kind, lines }: { kind: PurchasingKind; lines: DocumentLine[] }) {
  const receipt = kind === "receipts";
  const order = kind === "orders";
  return (
    <div className="overflow-x-auto">
      <table className="w-full text-sm">
        <thead className="border-b border-border text-left text-xs uppercase text-muted">
          <tr>
            <th className="px-4 py-2">#</th>
            <th className="px-4 py-2">Item</th>
            {order && <th className="px-4 py-2 text-right">Ordered</th>}
            {order && <th className="px-4 py-2 text-right">Received</th>}
            {receipt && <th className="px-4 py-2 text-right">Accepted</th>}
            {receipt && <th className="px-4 py-2 text-right">Rejected</th>}
            {receipt && <th className="px-4 py-2 text-right">Damaged</th>}
            {!order && !receipt && <th className="px-4 py-2 text-right">Qty</th>}
            {!receipt && <th className="px-4 py-2 text-right">Unit price</th>}
            {!receipt && <th className="px-4 py-2 text-right">Total</th>}
          </tr>
        </thead>
        <tbody className="divide-y divide-border">
          {lines.map((l) => (
            <tr key={l.id}>
              <td className="px-4 py-2 text-muted">{l.line_no}</td>
              <td className="px-4 py-2"><span className="font-mono text-xs">{l.part_number}</span> {l.description}</td>
              {order && <td className="px-4 py-2 text-right tabular-nums">{qty(l.quantity_ordered)}</td>}
              {order && <td className="px-4 py-2 text-right tabular-nums">{qty(l.quantity_received)}</td>}
              {receipt && <td className="px-4 py-2 text-right tabular-nums">{qty(l.quantity_accepted)}</td>}
              {receipt && <td className="px-4 py-2 text-right tabular-nums">{qty(l.quantity_rejected)}</td>}
              {receipt && <td className="px-4 py-2 text-right tabular-nums">{qty(l.quantity_damaged)}</td>}
              {!order && !receipt && <td className="px-4 py-2 text-right tabular-nums">{qty(l.quantity)}</td>}
              {!receipt && <td className="px-4 py-2 text-right"><MoneyText value={l.unit_price} /></td>}
              {!receipt && <td className="px-4 py-2 text-right"><MoneyText value={l.total} /></td>}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

/** One purchasing document: summary, lines, matching findings, allocations, history and workflow buttons. */
export function PurchasingDetailView({ kind, id }: { kind: PurchasingKind; id: string }) {
  const config = kinds[kind];
  const doc = useQuery({
    queryKey: ["purchasing", kind, "detail", id],
    queryFn: () => api.get<ApiItem<PurchasingDocument>>(`${config.path}/${id}`).then((r) => r.data),
  });
  const history = useQuery({
    queryKey: ["purchasing", kind, "history", id, doc.data?.status],
    queryFn: () => api.get<ApiList<HistoryEntry>>(`${config.path}/${id}/approvals`).then((r) => r.data),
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
            title={doc.data.number ?? doc.data.internal_reference ?? config.singular}
            description={config.title}
            actions={<WorkflowActions config={config} doc={doc.data} />}
          />
          <div className="space-y-6">
            <Card>
              <CardHeader title="Summary" />
              <div className="p-5"><DetailList items={summary(kind, doc.data)} /></div>
              {doc.data.status_reason && <p className="border-t border-border px-5 py-3 text-sm text-muted">Reason: {doc.data.status_reason}</p>}
              {doc.data.exception_reason && <p className="border-t border-border px-5 py-3 text-sm text-muted">Variance accepted: {doc.data.exception_reason}</p>}
            </Card>

            {doc.data.lines && doc.data.lines.length > 0 && (
              <Card>
                <CardHeader title="Lines" />
                <LinesTable kind={kind} lines={doc.data.lines} />
              </Card>
            )}

            {doc.data.matches && doc.data.matches.length > 0 && (
              <Card>
                <CardHeader title="Three-way matching findings" description="Differences between this invoice, the order and the goods received." />
                <ul className="divide-y divide-border text-sm">
                  {doc.data.matches.map((m) => (
                    <li key={m.id} className="px-5 py-2"><span className="font-medium">{humanize(m.code.toLowerCase())}</span>: {m.message}{m.expected !== null && ` (expected ${m.expected}, actual ${m.actual})`}</li>
                  ))}
                </ul>
              </Card>
            )}

            {doc.data.allocations && doc.data.allocations.length > 0 && (
              <Card>
                <CardHeader title="Allocations" description="How this payment is applied to supplier invoices." />
                <ul className="divide-y divide-border text-sm">
                  {doc.data.allocations.map((a) => (
                    <li key={a.id} className="flex items-center justify-between px-5 py-2">
                      <span>{a.invoice.internal_reference} · {a.invoice.invoice_number}</span>
                      <span className="flex items-center gap-3"><MoneyText value={a.amount} /><StatusBadge status={a.status} /></span>
                    </li>
                  ))}
                </ul>
              </Card>
            )}

            <Card>
              <CardHeader title="Approval history" />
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
