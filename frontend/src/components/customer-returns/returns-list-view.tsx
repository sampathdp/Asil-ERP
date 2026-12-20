"use client";

import { useQuery } from "@tanstack/react-query";
import Link from "next/link";
import { Plus } from "lucide-react";
import { RequirePermission } from "@/components/layout/require-permission";
import { ReturnsStatusBadge } from "@/components/customer-returns/returns-bits";
import { SalesMoney } from "@/components/sales/sales-bits";
import { DataTable, SearchInput, TablePagination, type Column } from "@/components/tables/data-table";
import { Button } from "@/components/ui/button";
import { Input, Select } from "@/components/ui/form-controls";
import { Card, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiList } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { type ReturnsKind, returnsKinds } from "@/lib/customer-returns";
import type { ReturnsDocument } from "@/lib/customer-returns-types";
import { toQuery, useListState } from "@/lib/hooks/use-list-state";

function columnsFor(kind: ReturnsKind): Column<ReturnsDocument>[] {
  const link = (d: ReturnsDocument) => (
    <Link href={`/customer-returns/${kind}/${d.id}`} className="font-mono text-xs font-medium text-ink hover:text-primary hover:underline">{d.number}</Link>
  );
  const customer: Column<ReturnsDocument> = { key: "customer", header: "Customer", cell: (d) => d.customer?.name ?? "—" };
  const invoice: Column<ReturnsDocument> = { key: "invoice", header: "Invoice", cell: (d) => d.invoice?.number ?? "—" };
  const status: Column<ReturnsDocument> = { key: "status", header: "Status", sortKey: "status", cell: (d) => <ReturnsStatusBadge status={d.status} label={d.status_label} /> };
  if (kind === "returns") {
    return [
      { key: "number", header: "Return", sortKey: "number", cell: link },
      customer,
      invoice,
      { key: "date", header: "Return date", sortKey: "return_date", cell: (d) => d.return_date },
      { key: "lines", header: "Lines", className: "text-right", cell: (d) => d.line_count ?? "—" },
      status,
    ];
  }
  return [
    { key: "number", header: "Credit note", sortKey: "number", cell: link },
    customer,
    { key: "return", header: "Return", cell: (d) => d.customer_return?.number ?? "—" },
    invoice,
    { key: "date", header: "Date", sortKey: "credit_date", cell: (d) => d.credit_date },
    { key: "total", header: "Total", className: "text-right", cell: (d) => <SalesMoney value={d.total} /> },
    status,
  ];
}

/** Searchable, filterable list of customer returns or credit notes. */
export function ReturnsListView({ kind }: { kind: ReturnsKind }) {
  const config = returnsKinds[kind];
  const { can } = useAuth();
  const list = useListState({ sort: "-created_at" });
  const query = useQuery({
    queryKey: ["customer-returns", kind, "list", list.params],
    queryFn: () => api.get<ApiList<ReturnsDocument>>(config.path, { query: toQuery(list.params) }),
    placeholderData: (previous) => previous,
  });

  return (
    <RequirePermission anyOf={[config.view]}>
      <PageHeader
        title={config.title}
        description={kind === "returns" ? "Goods customers send back against an issued invoice." : "Credit for goods that were received and accepted. Nothing is refunded or settled here."}
        actions={can(config.create) && <Link href={`/customer-returns/${kind}/create`}><Button icon={<Plus className="size-4" />}>New {config.singular}</Button></Link>}
      />
      <Card>
        <div className="flex flex-wrap items-center gap-3 border-b border-border p-4">
          <SearchInput value={list.search} onChange={list.setSearch} placeholder="Search by number, invoice or customer" />
          <Select aria-label="Filter by status" className="w-60" value={list.filter.status ?? ""} onChange={(e) => list.setFilter("status", e.target.value)}>
            <option value="">All statuses</option>
            {config.statuses.map((s) => <option key={s.value} value={s.value}>{s.label}</option>)}
          </Select>
          <Input aria-label="From date" type="date" className="w-40" value={list.filter.date_from ?? ""} onChange={(e) => list.setFilter("date_from", e.target.value)} />
          <Input aria-label="To date" type="date" className="w-40" value={list.filter.date_to ?? ""} onChange={(e) => list.setFilter("date_to", e.target.value)} />
        </div>
        <DataTable
          columns={columnsFor(kind)}
          rows={query.data?.data}
          rowKey={(d) => d.id}
          isLoading={query.isPending}
          error={query.error}
          onRetry={() => query.refetch()}
          sort={list.sort}
          onSortChange={list.setSort}
          emptyTitle={`No ${config.title.toLowerCase()} found`}
          emptyDescription="Change the search or filters."
        />
        <TablePagination pagination={query.data?.meta?.pagination} onPageChange={list.setPage} />
      </Card>
    </RequirePermission>
  );
}
