"use client";

import { useQuery } from "@tanstack/react-query";
import { Pencil, Plus } from "lucide-react";
import { useState } from "react";
import { RequirePermission } from "@/components/layout/require-permission";
import { ActiveBadge } from "@/components/master-data/status";
import { DataTable, SearchInput, TablePagination, type Column } from "@/components/tables/data-table";
import { Button } from "@/components/ui/button";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiList, ProductCategory, UnitOfMeasure } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { toQuery, useListState } from "@/lib/hooks/use-list-state";
import { useUnitOptions } from "@/lib/hooks/use-options";
import { Permission } from "@/lib/permissions";
import { CategoryFormDialog, UnitFormDialog } from "./catalog-dialogs";

export function ProductCatalogView() {
  return (
    <RequirePermission anyOf={[Permission.ProductsView]}>
      <PageHeader title="Categories & units" description="How products are grouped and counted." />
      <div className="grid gap-6 xl:grid-cols-5">
        <div className="xl:col-span-3">
          <CategoriesCard />
        </div>
        <div className="xl:col-span-2">
          <UnitsCard />
        </div>
      </div>
    </RequirePermission>
  );
}

function CategoriesCard() {
  const { can } = useAuth();
  const canManage = can(Permission.ProductsManageCatalog);
  const list = useListState({ sort: "name" });
  const [editing, setEditing] = useState<ProductCategory | "new" | null>(null);
  const categories = useQuery({
    queryKey: ["product-categories", "list", list.params],
    queryFn: () => api.get<ApiList<ProductCategory>>("/product-categories", { query: toQuery(list.params) }),
    placeholderData: (previous) => previous,
  });

  const columns: Column<ProductCategory>[] = [
    { key: "code", header: "Code", sortKey: "code", cell: (c) => <span className="font-mono text-xs">{c.code}</span> },
    { key: "name", header: "Name", sortKey: "name", cell: (c) => <span className="font-medium">{c.name}</span> },
    { key: "parent", header: "Parent", cell: (c) => c.parent?.name ?? <span className="text-muted">Top level</span> },
    { key: "status", header: "Status", cell: (c) => <ActiveBadge active={c.is_active} /> },
    ...(canManage
      ? [{
          key: "actions",
          header: "",
          className: "text-right",
          cell: (c: ProductCategory) => (
            <Button variant="ghost" size="sm" icon={<Pencil className="size-4" />} onClick={() => setEditing(c)} aria-label={`Edit ${c.name}`} />
          ),
        }]
      : []),
  ];

  return (
    <Card>
      <CardHeader
        title="Product categories"
        actions={canManage && <Button size="sm" icon={<Plus className="size-4" />} onClick={() => setEditing("new")}>New category</Button>}
      />
      <div className="border-b border-border p-4">
        <SearchInput value={list.search} onChange={list.setSearch} placeholder="Search code or name" />
      </div>
      <DataTable
        columns={columns}
        rows={categories.data?.data}
        rowKey={(c) => c.id}
        isLoading={categories.isPending}
        error={categories.error}
        onRetry={() => categories.refetch()}
        sort={list.sort}
        onSortChange={list.setSort}
        emptyTitle="No categories yet"
      />
      <TablePagination pagination={categories.data?.meta?.pagination} onPageChange={list.setPage} />
      {editing && <CategoryFormDialog category={editing === "new" ? null : editing} onClose={() => setEditing(null)} />}
    </Card>
  );
}

function UnitsCard() {
  const { can } = useAuth();
  const canManage = can(Permission.ProductsManageCatalog);
  const [editing, setEditing] = useState<UnitOfMeasure | "new" | null>(null);
  const units = useUnitOptions();

  const columns: Column<UnitOfMeasure>[] = [
    { key: "code", header: "Code", cell: (u) => <span className="font-mono text-xs">{u.code}</span> },
    { key: "name", header: "Name", cell: (u) => u.name },
    { key: "decimal", header: "Quantities", cell: (u) => (u.allows_decimal ? "Decimal" : "Whole") },
    { key: "status", header: "Status", cell: (u) => <ActiveBadge active={u.is_active} /> },
    ...(canManage
      ? [{
          key: "actions",
          header: "",
          className: "text-right",
          cell: (u: UnitOfMeasure) => (
            <Button variant="ghost" size="sm" icon={<Pencil className="size-4" />} onClick={() => setEditing(u)} aria-label={`Edit ${u.name}`} />
          ),
        }]
      : []),
  ];

  return (
    <Card>
      <CardHeader
        title="Units of measure"
        actions={canManage && <Button size="sm" icon={<Plus className="size-4" />} onClick={() => setEditing("new")}>New unit</Button>}
      />
      <DataTable
        columns={columns}
        rows={units.data}
        rowKey={(u) => u.id}
        isLoading={units.isPending}
        error={units.error}
        onRetry={() => units.refetch()}
        emptyTitle="No units yet"
      />
      {editing && <UnitFormDialog unit={editing === "new" ? null : editing} onClose={() => setEditing(null)} />}
    </Card>
  );
}
