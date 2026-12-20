"use client";

import { useQuery } from "@tanstack/react-query";
import { Plus } from "lucide-react";
import Link from "next/link";
import { RequirePermission } from "@/components/layout/require-permission";
import { StatusBadge } from "@/components/imports/imports-bits";
import { DataTable, SearchInput, TablePagination, type Column } from "@/components/tables/data-table";
import { Button } from "@/components/ui/button";
import { Input, Select } from "@/components/ui/form-controls";
import { Card, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiList } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { toQuery, useListState } from "@/lib/hooks/use-list-state";
import { shipmentStatuses, shipmentTypes } from "@/lib/imports";
import type { Shipment } from "@/lib/imports-types";
import { Permission } from "@/lib/permissions";

const columns: Column<Shipment>[] = [
  {
    key: "number", header: "Shipment", sortKey: "number",
    cell: (s) => <Link href={`/imports/shipments/${s.id}`} className="font-mono text-xs font-medium text-ink hover:text-primary hover:underline">{s.number}</Link>,
  },
  { key: "name", header: "Name", cell: (s) => s.name },
  { key: "supplier", header: "Supplier", cell: (s) => s.supplier?.name ?? "—" },
  { key: "type", header: "Type", cell: (s) => s.shipment_type_label },
  { key: "warehouse", header: "Destination", cell: (s) => s.warehouse?.name ?? "—" },
  { key: "eta", header: "ETA", sortKey: "estimated_arrival_date", cell: (s) => s.estimated_arrival_date ?? "—" },
  { key: "items", header: "Items", className: "text-right", cell: (s) => s.item_count ?? 0 },
  { key: "status", header: "Status", cell: (s) => <StatusBadge status={s.status} label={s.status_label} /> },
];

export function ShipmentsListView() {
  const { can } = useAuth();
  const list = useListState({ sort: "-created_at" });
  const query = useQuery({
    queryKey: ["imports", "shipments", "list", list.params],
    queryFn: () => api.get<ApiList<Shipment>>("/imports/shipments", { query: toQuery(list.params) }),
    placeholderData: (previous) => previous,
  });

  return (
    <RequirePermission anyOf={[Permission.ImportShipmentsView]}>
      <PageHeader
        title="Import shipments"
        description="Search, filter and open import shipments."
        actions={can(Permission.ImportShipmentsCreate) && <Link href="/imports/shipments/create"><Button icon={<Plus className="size-4" />}>New shipment</Button></Link>}
      />
      <Card>
        <div className="flex flex-wrap items-center gap-3 border-b border-border p-4">
          <SearchInput value={list.search} onChange={list.setSearch} placeholder="Search number, name, tracking, B/L or container" />
          <Select aria-label="Filter by status" className="w-48" value={list.filter.status ?? ""} onChange={(e) => list.setFilter("status", e.target.value)}>
            <option value="">All statuses</option>
            {shipmentStatuses.map((s) => <option key={s.value} value={s.value}>{s.label}</option>)}
          </Select>
          <Select aria-label="Filter by type" className="w-40" value={list.filter.shipment_type ?? ""} onChange={(e) => list.setFilter("shipment_type", e.target.value)}>
            <option value="">All types</option>
            {shipmentTypes.map((s) => <option key={s.value} value={s.value}>{s.label}</option>)}
          </Select>
          <Input aria-label="ETA from" type="date" className="w-40" value={list.filter.eta_from ?? ""} onChange={(e) => list.setFilter("eta_from", e.target.value)} />
          <Input aria-label="ETA to" type="date" className="w-40" value={list.filter.eta_to ?? ""} onChange={(e) => list.setFilter("eta_to", e.target.value)} />
        </div>
        <DataTable
          columns={columns}
          rows={query.data?.data}
          rowKey={(s) => s.id}
          isLoading={query.isPending}
          error={query.error}
          onRetry={() => query.refetch()}
          sort={list.sort}
          onSortChange={list.setSort}
          emptyTitle="No shipments found"
          emptyDescription="Change the search or filters, or create a new shipment."
        />
        <TablePagination pagination={query.data?.meta?.pagination} onPageChange={list.setPage} />
      </Card>
    </RequirePermission>
  );
}
