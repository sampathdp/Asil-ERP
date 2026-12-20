"use client";

import { useQuery } from "@tanstack/react-query";
import Link from "next/link";
import { Money, PaymentStatusBadge } from "@/components/accounts-receivable/ar-bits";
import { RequirePermission } from "@/components/layout/require-permission";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiItem } from "@/lib/api/types";
import { Permission } from "@/lib/permissions";

interface Counted { count: number; amount: string }
interface Dashboard {
  as_of: string;
  total_receivables: string;
  overdue: string;
  current: string;
  partially_paid_invoices: number;
  unpaid_invoices: number;
  unallocated_advances: string;
  unallocated_credits: string;
  pending_bank_verification: Counted;
  outstanding_cheques: Counted;
  pending_credit_notes: Counted;
  invoices_awaiting_posting: Counted;
  todays_collections: Counted;
  recent_payments: { id: string; number: string; method: string; amount: string; status: string; collection_date: string; customer_name: string }[];
}

function Tile({ label, children, hint }: { label: string; children: React.ReactNode; hint?: string }) {
  return (
    <Card>
      <div className="p-5">
        <p className="text-xs uppercase tracking-wide text-muted">{label}</p>
        <p className="mt-1 text-xl font-semibold text-ink">{children}</p>
        {hint && <p className="mt-1 text-xs text-muted">{hint}</p>}
      </div>
    </Card>
  );
}

/** Receivables position, what is waiting on someone, and the latest payments. */
export function ArDashboardView() {
  const query = useQuery({ queryKey: ["accounts-receivable", "dashboard"], queryFn: () => api.get<ApiItem<Dashboard>>("/accounts-receivable/dashboard").then((r) => r.data) });
  const d = query.data;
  return (
    <RequirePermission anyOf={[Permission.ReceivablesView]}>
      <PageHeader title="Accounts receivable" description="What customers owe, what has been collected, and what still needs checking." />
      {query.isPending ? (
        <Spinner label="Loading receivables" />
      ) : query.error ? (
        <ErrorState error={query.error} onRetry={() => query.refetch()} />
      ) : (
        d && (
          <div className="space-y-6">
            <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
              <Tile label="Total receivables" hint={`As of ${d.as_of}`}><Money value={d.total_receivables} /></Tile>
              <Tile label="Overdue"><Money value={d.overdue} /></Tile>
              <Tile label="Not yet due"><Money value={d.current} /></Tile>
              <Tile label="Today's collections" hint={`${d.todays_collections.count} verified`}><Money value={d.todays_collections.amount} /></Tile>
              <Tile label="Unallocated advances"><Money value={d.unallocated_advances} /></Tile>
              <Tile label="Unallocated credits"><Money value={d.unallocated_credits} /></Tile>
              <Tile label="Bank transfers to verify" hint={`${d.pending_bank_verification.count} waiting. Not counted as received.`}><Money value={d.pending_bank_verification.amount} /></Tile>
              <Tile label="Cheques awaiting clearance" hint={`${d.outstanding_cheques.count} waiting. Not counted as received.`}><Money value={d.outstanding_cheques.amount} /></Tile>
              <Tile label="Invoices awaiting posting" hint={`${d.invoices_awaiting_posting.count} invoices`}><Money value={d.invoices_awaiting_posting.amount} /></Tile>
              <Tile label="Credit notes awaiting posting" hint={`${d.pending_credit_notes.count} notes`}><Money value={d.pending_credit_notes.amount} /></Tile>
              <Tile label="Unpaid invoices">{d.unpaid_invoices}</Tile>
              <Tile label="Partly paid invoices">{d.partially_paid_invoices}</Tile>
            </div>
            <Card>
              <CardHeader title="Recent payments" />
              {d.recent_payments.length === 0 ? (
                <p className="px-5 py-4 text-sm text-muted">No payments yet.</p>
              ) : (
                <ul className="divide-y divide-border text-sm">
                  {d.recent_payments.map((p) => (
                    <li key={p.id} className="flex flex-wrap items-center justify-between gap-2 px-5 py-2">
                      <span>
                        <Link href={`/accounts-receivable/payments/${p.id}`} className="font-mono text-xs font-medium hover:underline">{p.number}</Link> · {p.customer_name} · {p.collection_date}
                      </span>
                      <span className="flex items-center gap-3"><Money value={p.amount} /><PaymentStatusBadge status={p.status} /></span>
                    </li>
                  ))}
                </ul>
              )}
            </Card>
          </div>
        )
      )}
    </RequirePermission>
  );
}
