"use client";

import { useQuery } from "@tanstack/react-query";
import { Plus } from "lucide-react";
import Link from "next/link";
import { RequirePermission } from "@/components/layout/require-permission";
import { SalesMoney, SalesStatusBadge } from "@/components/sales/sales-bits";
import { DataTable, SearchInput, TablePagination, type Column } from "@/components/tables/data-table";
import { Button } from "@/components/ui/button";
import { Input, Select } from "@/components/ui/form-controls";
import { Card, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiList } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { toQuery, useListState } from "@/lib/hooks/use-list-state";
import { type SalesKind, salesKinds } from "@/lib/sales";
import type { SalesDocument } from "@/lib/sales-types";

function columnsFor(kind: SalesKind): Column<SalesDocument>[] {
  const link = (d: SalesDocument) => (
    <Link href={`/sales/${kind}/${d.id}`} className="font-mono text-xs font-medium text-ink hover:text-primary hover:underline">{d.number}</Link>
  );
  const customer: Column<SalesDocument> = { key: "customer", header: "Customer", cell: (d) => d.customer?.name ?? d.order?.customer ?? "—" };
  const status: Column<SalesDocument> = { key: "status", header: "Status", sortKey: "status", cell: (d) => <SalesStatusBadge status={d.status} label={d.status_label} /> };
  const total: Column<SalesDocument> = { key: "total", header: "Total", className: "text-right", cell: (d) => <SalesMoney value={d.total} /> };
  switch (kind) {
    case "quotations":
      return [
        { key: "number", header: "Quotation", sortKey: "number", cell: link },
        customer,
        { key: "date", header: "Date", sortKey: "quotation_date", cell: (d) => d.quotation_date },
        { key: "valid", header: "Valid until", cell: (d) => d.valid_until },
        total,
        status,
      ];
    case "orders":
      return [
        { key: "number", header: "Order", sortKey: "number", cell: link },
        customer,
        { key: "date", header: "Order date", sortKey: "order_date", cell: (d) => d.order_date },
        { key: "required", header: "Required", cell: (d) => d.required_date ?? "—" },
        { key: "terms", header: "Terms", cell: (d) => `${d.sales_channel ?? ""} · ${d.payment_terms ?? ""}` },
        total,
        status,
      ];
    case "picks":
      return [
        { key: "number", header: "Pick list", sortKey: "number", cell: link },
        { key: "order", header: "Order", cell: (d) => d.order?.number ?? "—" },
        customer,
        { key: "warehouse", header: "Warehouse", cell: (d) => d.warehouse?.name ?? "—" },
        status,
      ];
    case "dispatches":
      return [
        { key: "number", header: "Dispatch", sortKey: "number", cell: link },
        { key: "order", header: "Order", cell: (d) => d.order?.number ?? "—" },
        customer,
        { key: "date", header: "Dispatched", sortKey: "dispatch_date", cell: (d) => d.dispatch_date },
        { key: "vehicle", header: "Vehicle", cell: (d) => d.vehicle_number ?? "—" },
        status,
      ];
    case "invoices":
      return [
        { key: "number", header: "Invoice", sortKey: "number", cell: link },
        { key: "order", header: "Order", cell: (d) => d.order?.number ?? "—" },
        customer,
        { key: "date", header: "Date", sortKey: "invoice_date", cell: (d) => d.invoice_date },
        { key: "due", header: "Due", cell: (d) => d.due_date ?? "—" },
        total,
        status,
      ];
  }
}

/** Searchable, filterable list of one kind of sales document. */
export function SalesListView({ kind }: { kind: SalesKind }) {
  const config = salesKinds[kind];
  const { can } = useAuth();
  const list = useListState({ sort: "-created_at" });

  const query = useQuery({
    queryKey: ["sales", kind, "list", list.params],
    queryFn: () => api.get<ApiList<SalesDocument>>(config.path, { query: toQuery(list.params) }),
    placeholderData: (previous) => previous,
  });

  return (
    <RequirePermission anyOf={[config.view]}>
      <PageHeader
        title={config.title}
        description={config.fromOrder ? `Search and open ${config.title.toLowerCase()}. They are created from an approved sales order.` : `Search, filter and open ${config.title.toLowerCase()}.`}
        actions={
          can(config.create) && !config.fromOrder && (
            <Link href={`/sales/${kind}/create`}><Button icon={<Plus className="size-4" />}>New {config.singular}</Button></Link>
          )
        }
      />
      <Card>
        <div className="flex flex-wrap items-center gap-3 border-b border-border p-4">
          <SearchInput value={list.search} onChange={list.setSearch} placeholder="Search by number or customer" />
          <Select aria-label="Filter by status" className="w-52" value={list.filter.status ?? ""} onChange={(e) => list.setFilter("status", e.target.value)}>
            <option value="">All statuses</option>
            {config.statuses.map((s) => <option key={s.value} value={s.value}>{s.label}</option>)}
          </Select>
          {kind !== "picks" && (
            <>
            <Input aria-label="From date" type="date" className="w-40" value={list.filter.date_from ?? ""} onChange={(e) => list.setFilter("date_from", e.target.value)} />
            <Input aria-label="To date" type="date" className="w-40" value={list.filter.date_to ?? ""} onChange={(e) => list.setFilter("date_to", e.target.value)} />
            </>
          )}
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
