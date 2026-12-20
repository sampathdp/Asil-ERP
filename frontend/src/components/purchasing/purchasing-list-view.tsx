"use client";

import { useQuery } from "@tanstack/react-query";
import { Plus } from "lucide-react";
import Link from "next/link";
import { MoneyText, StatusBadge } from "@/components/purchasing/purchasing-bits";
import { RequirePermission } from "@/components/layout/require-permission";
import { DataTable, SearchInput, TablePagination, type Column } from "@/components/tables/data-table";
import { Button } from "@/components/ui/button";
import { Input, Select } from "@/components/ui/form-controls";
import { Card, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiList } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { toQuery, useListState } from "@/lib/hooks/use-list-state";
import { type PurchasingKind, kinds } from "@/lib/purchasing";
import type { PurchasingDocument } from "@/lib/purchasing-types";

function reference(doc: PurchasingDocument): string {
  return doc.number ?? doc.internal_reference ?? doc.id;
}

function columnsFor(kind: PurchasingKind): Column<PurchasingDocument>[] {
  const link = (doc: PurchasingDocument) => (
    <Link href={`/purchasing/${kind}/${doc.id}`} className="font-mono text-xs font-medium text-ink hover:text-primary hover:underline">
      {reference(doc)}
    </Link>
  );
  const supplier: Column<PurchasingDocument> = { key: "supplier", header: "Supplier", cell: (d) => d.supplier?.name ?? "—" };
  const status: Column<PurchasingDocument> = { key: "status", header: "Status", sortKey: "status", cell: (d) => <StatusBadge status={d.status} label={d.status_label} /> };
  switch (kind) {
    case "orders":
      return [
        { key: "number", header: "Order", sortKey: "number", cell: link },
        supplier,
        { key: "date", header: "Order date", sortKey: "order_date", cell: (d) => d.order_date },
        { key: "expected", header: "Expected", cell: (d) => d.expected_delivery_date ?? "—" },
        { key: "total", header: "Total", className: "text-right", cell: (d) => <MoneyText value={d.total} /> },
        status,
      ];
    case "receipts":
      return [
        { key: "number", header: "Receipt", sortKey: "number", cell: link },
        supplier,
        { key: "order", header: "Purchase order", cell: (d) => d.purchase_order?.number ?? "—" },
        { key: "date", header: "Received", sortKey: "received_date", cell: (d) => d.received_date },
        status,
      ];
    case "invoices":
      return [
        { key: "ref", header: "Reference", sortKey: "internal_reference", cell: link },
        { key: "invoice", header: "Supplier invoice no.", cell: (d) => d.invoice_number },
        supplier,
        { key: "due", header: "Due", sortKey: "due_date", cell: (d) => <span className={d.is_overdue ? "font-medium text-danger" : undefined}>{d.due_date}</span> },
        { key: "total", header: "Total", className: "text-right", cell: (d) => <MoneyText value={d.total} /> },
        { key: "outstanding", header: "Outstanding", className: "text-right", cell: (d) => <MoneyText value={d.outstanding} /> },
        status,
      ];
    case "payments":
      return [
        { key: "number", header: "Payment", sortKey: "number", cell: link },
        supplier,
        { key: "date", header: "Date", sortKey: "payment_date", cell: (d) => d.payment_date },
        { key: "method", header: "Method", cell: (d) => d.method_label ?? d.method },
        { key: "amount", header: "Amount", className: "text-right", cell: (d) => <MoneyText value={d.amount} /> },
        { key: "unallocated", header: "Unallocated", className: "text-right", cell: (d) => <MoneyText value={d.unallocated_amount} /> },
        status,
      ];
    case "credit-notes":
      return [
        { key: "number", header: "Credit note", sortKey: "number", cell: link },
        { key: "supplier-no", header: "Supplier credit note no.", cell: (d) => d.credit_note_number },
        supplier,
        { key: "date", header: "Date", sortKey: "credit_date", cell: (d) => d.credit_date },
        { key: "total", header: "Total", className: "text-right", cell: (d) => <MoneyText value={d.total} /> },
        status,
      ];
  }
}

/** Searchable, filterable list of one kind of purchasing document. */
export function PurchasingListView({ kind }: { kind: PurchasingKind }) {
  const config = kinds[kind];
  const { can } = useAuth();
  const list = useListState({ sort: "-created_at" });

  const query = useQuery({
    queryKey: ["purchasing", kind, "list", list.params],
    queryFn: () => api.get<ApiList<PurchasingDocument>>(config.path, { query: toQuery(list.params) }),
    placeholderData: (previous) => previous,
  });

  return (
    <RequirePermission anyOf={[config.view]}>
      <PageHeader
        title={config.title}
        description={`Search, filter and open ${config.title.toLowerCase()}.`}
        actions={
          can(config.create) && (
            <Link href={`/purchasing/${kind}/create`}><Button icon={<Plus className="size-4" />}>New {config.singular}</Button></Link>
          )
        }
      />
      <Card>
        <div className="flex flex-wrap items-center gap-3 border-b border-border p-4">
          <SearchInput value={list.search} onChange={list.setSearch} placeholder="Search by number or reference" />
          <Select aria-label="Filter by status" className="w-48" value={list.filter.status ?? ""} onChange={(e) => list.setFilter("status", e.target.value)}>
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
          emptyDescription="Change the search or filters, or create a new one."
        />
        <TablePagination pagination={query.data?.meta?.pagination} onPageChange={list.setPage} />
      </Card>
    </RequirePermission>
  );
}
