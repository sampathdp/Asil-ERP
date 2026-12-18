"use client";

import { useQuery } from "@tanstack/react-query";
import { Plus } from "lucide-react";
import Link from "next/link";
import { useState } from "react";
import { RequirePermission } from "@/components/layout/require-permission";
import { ActiveBadge } from "@/components/master-data/status";
import { DataTable, SearchInput, TablePagination, type Column } from "@/components/tables/data-table";
import { Button } from "@/components/ui/button";
import { Select } from "@/components/ui/form-controls";
import { Card, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiList, Warehouse } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { toQuery, useListState } from "@/lib/hooks/use-list-state";
import { useBranchOptions } from "@/lib/hooks/use-options";
import { Permission } from "@/lib/permissions";
import { WarehouseFormDialog } from "./warehouse-form-dialog";

export function WarehousesView() {
  const { can } = useAuth();
  const list = useListState({ sort: "name" });
  const [creating, setCreating] = useState(false);
  const branches = useBranchOptions();

  const warehouses = useQuery({
    queryKey: ["warehouses", "list", list.params],
    queryFn: () => api.get<ApiList<Warehouse>>("/warehouses", { query: toQuery(list.params) }),
    placeholderData: (previous) => previous,
  });

  const columns: Column<Warehouse>[] = [
    { key: "code", header: "Code", sortKey: "code", cell: (w) => <span className="font-mono text-xs">{w.code}</span> },
    {
      key: "name",
      header: "Name",
      sortKey: "name",
      cell: (w) => <Link href={`/warehouses/${w.id}`} className="font-medium text-ink hover:text-primary hover:underline">{w.name}</Link>,
    },
    { key: "branch", header: "Branch", cell: (w) => w.branch?.name ?? "—" },
    { key: "area", header: "Area", cell: (w) => [w.city, w.district].filter(Boolean).join(", ") || "—" },
    { key: "status", header: "Status", cell: (w) => <ActiveBadge active={w.is_active} /> },
  ];

  return (
    <RequirePermission anyOf={[Permission.WarehousesView]}>
      <PageHeader
        title="Warehouses"
        description="Where stock is kept, and how each warehouse is laid out."
        actions={can(Permission.WarehousesCreate) && <Button icon={<Plus className="size-4" />} onClick={() => setCreating(true)}>New warehouse</Button>}
      />
      <Card>
        <div className="flex flex-wrap items-center gap-3 border-b border-border p-4">
          <SearchInput value={list.search} onChange={list.setSearch} placeholder="Search code, name or city" />
          {can(Permission.BranchesView) && (
            <Select aria-label="Filter by branch" className="w-52" value={list.filter.branch_id ?? ""} onChange={(event) => list.setFilter("branch_id", event.target.value)}>
              <option value="">All branches</option>
              {branches.data?.map((branch) => <option key={branch.id} value={branch.id}>{branch.name}</option>)}
            </Select>
          )}
          <Select aria-label="Filter by status" className="w-40" value={list.filter.is_active ?? ""} onChange={(event) => list.setFilter("is_active", event.target.value)}>
            <option value="">All statuses</option>
            <option value="1">Active</option>
            <option value="0">Inactive</option>
          </Select>
        </div>
        <DataTable
          columns={columns}
          rows={warehouses.data?.data}
          rowKey={(w) => w.id}
          isLoading={warehouses.isPending}
          error={warehouses.error}
          onRetry={() => warehouses.refetch()}
          sort={list.sort}
          onSortChange={list.setSort}
          emptyTitle="No warehouses found"
        />
        <TablePagination pagination={warehouses.data?.meta?.pagination} onPageChange={list.setPage} />
      </Card>
      {creating && <WarehouseFormDialog warehouse={null} onClose={() => setCreating(false)} />}
    </RequirePermission>
  );
}
