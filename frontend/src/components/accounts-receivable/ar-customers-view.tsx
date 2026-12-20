"use client";

import { useQuery } from "@tanstack/react-query";
import Link from "next/link";
import { Money } from "@/components/accounts-receivable/ar-bits";
import { RequirePermission } from "@/components/layout/require-permission";
import { DataTable, SearchInput, TablePagination, type Column } from "@/components/tables/data-table";
import { Select } from "@/components/ui/form-controls";
import { Card, PageHeader } from "@/components/ui/surface";
import type { ArAccount } from "@/lib/accounts-receivable";
import { api } from "@/lib/api/client";
import type { ApiList } from "@/lib/api/types";
import { toQuery, useListState } from "@/lib/hooks/use-list-state";
import { Permission } from "@/lib/permissions";

const columns: Column<ArAccount>[] = [
  { key: "customer", header: "Customer", cell: (a) => <Link href={`/accounts-receivable/customers/${a.customer_id}`} className="font-medium hover:underline">{a.shop_name} <span className="font-mono text-xs text-muted">{a.code}</span></Link> },
  { key: "rep", header: "Representative", cell: (a) => a.representative ?? "—" },
  { key: "balance", header: "Balance", className: "text-right", cell: (a) => <Money value={a.outstanding_balance} currency={a.currency_code} /> },
  { key: "overdue", header: "Overdue", className: "text-right", cell: (a) => <Money value={a.overdue_balance} currency={a.currency_code} /> },
  { key: "credit", header: "Unallocated credit", className: "text-right", cell: (a) => <Money value={a.unallocated_credit} currency={a.currency_code} /> },
  { key: "limit", header: "Available credit", className: "text-right", cell: (a) => <Money value={a.available_credit} currency={a.currency_code} /> },
];

/** Customer accounts with balance, overdue amount and available credit. */
export function ArCustomersView() {
  const list = useListState();
  const query = useQuery({
    queryKey: ["accounts-receivable", "customers", list.params],
    queryFn: () => api.get<ApiList<ArAccount>>("/accounts-receivable/customers", { query: toQuery(list.params) }),
    placeholderData: (previous) => previous,
  });
  return (
    <RequirePermission anyOf={[Permission.ReceivablesView]}>
      <PageHeader title="Customer accounts" description="Balances come from the receivable ledger, not from edited totals." />
      <Card>
        <div className="flex flex-wrap items-center gap-3 border-b border-border p-4">
          <SearchInput value={list.search} onChange={list.setSearch} placeholder="Search by name or code" />
          <Select aria-label="Balance filter" className="w-52" value={list.filter.has_balance ?? ""} onChange={(e) => list.setFilter("has_balance", e.target.value)}>
            <option value="">All customers</option>
            <option value="1">With a balance</option>
          </Select>
        </div>
        <DataTable columns={columns} rows={query.data?.data} rowKey={(a) => a.customer_id} isLoading={query.isPending} error={query.error} onRetry={() => query.refetch()} emptyTitle="No customer accounts" emptyDescription="Post an invoice to open an account." />
        <TablePagination pagination={query.data?.meta?.pagination} onPageChange={list.setPage} />
      </Card>
    </RequirePermission>
  );
}
