"use client";

import { useQuery } from "@tanstack/react-query";
import Link from "next/link";
import { Plus } from "lucide-react";
import { ChequeStatusBadge, Money, PaymentStatusBadge } from "@/components/accounts-receivable/ar-bits";
import { RequirePermission } from "@/components/layout/require-permission";
import { DataTable, SearchInput, TablePagination, type Column } from "@/components/tables/data-table";
import { Button } from "@/components/ui/button";
import { Input, Select } from "@/components/ui/form-controls";
import { Card, PageHeader } from "@/components/ui/surface";
import { type ArCheque, type ArPayment, paymentStatuses } from "@/lib/accounts-receivable";
import { api } from "@/lib/api/client";
import type { ApiList } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { toQuery, useListState } from "@/lib/hooks/use-list-state";
import { Permission, type PermissionName } from "@/lib/permissions";

export type PaymentsKind = "payments" | "bank-transfers" | "collections" | "cheques";

const kinds: Record<PaymentsKind, { title: string; description: string; view: PermissionName[] }> = {
  payments: { title: "Customer payments", description: "Money customers pay. Nothing reduces a balance until it is verified or cleared.", view: [Permission.CustomerPaymentsView] },
  "bank-transfers": { title: "Bank transfers", description: "Transfers stay unverified, and are not counted as received, until someone checks the bank.", view: [Permission.BankTransfersView] },
  collections: { title: "Representative collections", description: "Payments collected in the field, waiting for cashier verification.", view: [Permission.CollectionsView] },
  cheques: { title: "Cheques", description: "A cheque reduces the balance only when it clears.", view: [Permission.CustomerChequesView] },
};

const paymentColumns: Column<ArPayment>[] = [
  { key: "number", header: "Receipt", sortKey: "number", cell: (p) => <Link href={`/accounts-receivable/payments/${p.id}`} className="font-mono text-xs font-medium hover:underline">{p.number}</Link> },
  { key: "customer", header: "Customer", cell: (p) => p.customer.name },
  { key: "method", header: "Method", cell: (p) => p.method_label },
  { key: "date", header: "Date", sortKey: "collection_date", cell: (p) => p.collection_date },
  { key: "rep", header: "Representative", cell: (p) => p.representative ?? "—" },
  { key: "amount", header: "Amount", sortKey: "amount", className: "text-right", cell: (p) => <Money value={p.amount} currency={p.currency_code} /> },
  { key: "unallocated", header: "Unallocated", className: "text-right", cell: (p) => <Money value={p.unallocated_amount} currency={p.currency_code} /> },
  { key: "status", header: "Status", cell: (p) => <PaymentStatusBadge status={p.status} label={p.status_label} /> },
];

const chequeColumns: Column<ArCheque>[] = [
  { key: "number", header: "Cheque", cell: (c) => <Link href={`/accounts-receivable/cheques/${c.id}`} className="font-mono text-xs font-medium hover:underline">{c.cheque_number}</Link> },
  { key: "customer", header: "Customer", cell: (c) => c.customer.name },
  { key: "bank", header: "Bank", cell: (c) => c.bank_name },
  { key: "date", header: "Cheque date", sortKey: "cheque_date", cell: (c) => c.cheque_date },
  { key: "amount", header: "Amount", sortKey: "amount", className: "text-right", cell: (c) => <Money value={c.amount} /> },
  { key: "payment", header: "Receipt", cell: (c) => c.payment.number },
  { key: "status", header: "Status", cell: (c) => <ChequeStatusBadge status={c.status} label={c.status_label} /> },
];

/** List of customer payments, bank transfers, representative collections or cheques. */
export function ArPaymentsView({ kind }: { kind: PaymentsKind }) {
  const config = kinds[kind];
  const { can } = useAuth();
  const list = useListState({ sort: "-created_at" });
  const query = useQuery({
    queryKey: ["accounts-receivable", kind, list.params],
    queryFn: () => api.get<ApiList<ArPayment & ArCheque>>(`/accounts-receivable/${kind}`, { query: toQuery(list.params) }),
    placeholderData: (previous) => previous,
  });
  const statuses = kind === "cheques" ? [["received", "Received"], ["deposited", "Deposited"], ["cleared", "Cleared"], ["dishonoured", "Dishonoured"], ["cancelled", "Cancelled"]] : paymentStatuses.map((s) => [s.value, s.label]);
  return (
    <RequirePermission anyOf={config.view}>
      <PageHeader title={config.title} description={config.description} actions={kind !== "cheques" && can(Permission.CustomerPaymentsCreate) && <Link href="/accounts-receivable/payments/create"><Button icon={<Plus className="size-4" />}>Record payment</Button></Link>} />
      <Card>
        <div className="flex flex-wrap items-center gap-3 border-b border-border p-4">
          <SearchInput value={list.search} onChange={list.setSearch} placeholder="Search by number, reference or customer" />
          <Select aria-label="Filter by status" className="w-56" value={list.filter.status ?? ""} onChange={(e) => list.setFilter("status", e.target.value)}>
            <option value="">All statuses</option>
            {statuses.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
          </Select>
          {kind === "payments" && (
            <Select aria-label="Filter by method" className="w-44" value={list.filter.method ?? ""} onChange={(e) => list.setFilter("method", e.target.value)}>
              <option value="">All methods</option>
              <option value="cash">Cash</option><option value="bank_transfer">Bank transfer</option><option value="cheque">Cheque</option><option value="other">Other</option>
            </Select>
          )}
          <Input aria-label="From date" type="date" className="w-40" value={list.filter.date_from ?? ""} onChange={(e) => list.setFilter("date_from", e.target.value)} />
          <Input aria-label="To date" type="date" className="w-40" value={list.filter.date_to ?? ""} onChange={(e) => list.setFilter("date_to", e.target.value)} />
        </div>
        {kind === "cheques" ? (
          <DataTable columns={chequeColumns} rows={query.data?.data as unknown as ArCheque[] | undefined} rowKey={(c) => c.id} isLoading={query.isPending} error={query.error} onRetry={() => query.refetch()} sort={list.sort} onSortChange={list.setSort} emptyTitle="No cheques found" emptyDescription="Change the search or filters." />
        ) : (
          <DataTable columns={paymentColumns} rows={query.data?.data as unknown as ArPayment[] | undefined} rowKey={(p) => p.id} isLoading={query.isPending} error={query.error} onRetry={() => query.refetch()} sort={list.sort} onSortChange={list.setSort} emptyTitle="No payments found" emptyDescription="Change the search or filters." />
        )}
        <TablePagination pagination={query.data?.meta?.pagination} onPageChange={list.setPage} />
      </Card>
    </RequirePermission>
  );
}
