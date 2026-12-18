"use client";

import { useQuery } from "@tanstack/react-query";
import { Pencil, Plus } from "lucide-react";
import { useState } from "react";
import { RequirePermission } from "@/components/layout/require-permission";
import { DataTable, SearchInput, TablePagination, type Column } from "@/components/tables/data-table";
import { Button } from "@/components/ui/button";
import { Select } from "@/components/ui/form-controls";
import { Badge, Card, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiList, Branch } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { toQuery, useListState } from "@/lib/hooks/use-list-state";
import { Permission } from "@/lib/permissions";
import { BranchFormDialog, branchTypes } from "./branch-form-dialog";

export function BranchesView() {
  const { can } = useAuth();
  const list = useListState({ sort: "name" });
  const [editing, setEditing] = useState<Branch | "new" | null>(null);

  const branches = useQuery({
    queryKey: ["branches", "list", list.params],
    queryFn: () => api.get<ApiList<Branch>>("/branches", { query: toQuery(list.params) }),
    placeholderData: (previous) => previous,
  });

  const columns: Column<Branch>[] = [
    { key: "code", header: "Code", sortKey: "code", cell: (branch) => <span className="font-mono text-xs">{branch.code}</span> },
    { key: "name", header: "Name", sortKey: "name", cell: (branch) => <span className="font-medium text-ink">{branch.name}</span> },
    { key: "type", header: "Type", cell: (branch) => branch.type_label },
    { key: "city", header: "City", cell: (branch) => branch.city ?? "—" },
    { key: "contact", header: "Contact", cell: (branch) => branch.phone ?? branch.email ?? "—" },
    {
      key: "status",
      header: "Status",
      cell: (branch) => <Badge tone={branch.is_active ? "success" : "neutral"}>{branch.is_active ? "Active" : "Inactive"}</Badge>,
    },
    {
      key: "actions",
      header: "",
      className: "text-right",
      cell: (branch) =>
        can(Permission.BranchesUpdate) && (
          <Button variant="ghost" size="sm" icon={<Pencil className="size-4" />} onClick={() => setEditing(branch)} aria-label={`Edit ${branch.name}`} />
        ),
    },
  ];

  return (
    <RequirePermission anyOf={[Permission.BranchesView]}>
      <PageHeader
        title="Branches"
        description="Head office, warehouses, showrooms and outlets."
        actions={can(Permission.BranchesCreate) && <Button icon={<Plus className="size-4" />} onClick={() => setEditing("new")}>New branch</Button>}
      />
      <Card>
        <div className="flex flex-wrap items-center gap-3 border-b border-border p-4">
          <SearchInput value={list.search} onChange={list.setSearch} placeholder="Search code, name or city" />
          <Select aria-label="Filter by type" className="w-44" value={list.filter.type ?? ""} onChange={(event) => list.setFilter("type", event.target.value)}>
            <option value="">All types</option>
            {branchTypes.map((type) => <option key={type.value} value={type.value}>{type.label}</option>)}
          </Select>
          <Select aria-label="Filter by status" className="w-40" value={list.filter.is_active ?? ""} onChange={(event) => list.setFilter("is_active", event.target.value)}>
            <option value="">All statuses</option>
            <option value="1">Active</option>
            <option value="0">Inactive</option>
          </Select>
        </div>
        <DataTable
          columns={columns}
          rows={branches.data?.data}
          rowKey={(branch) => branch.id}
          isLoading={branches.isPending}
          error={branches.error}
          onRetry={() => branches.refetch()}
          sort={list.sort}
          onSortChange={list.setSort}
          emptyTitle="No branches found"
        />
        <TablePagination pagination={branches.data?.meta?.pagination} onPageChange={list.setPage} />
      </Card>
      {editing && <BranchFormDialog branch={editing === "new" ? null : editing} onClose={() => setEditing(null)} />}
    </RequirePermission>
  );
}
