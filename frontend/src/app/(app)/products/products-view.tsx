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
import type { ApiList, Product } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { toQuery, useListState } from "@/lib/hooks/use-list-state";
import { useCategoryOptions } from "@/lib/hooks/use-options";
import { Permission } from "@/lib/permissions";
import { ProductFormDialog } from "./product-form-dialog";

export function ProductsView() {
  const { can } = useAuth();
  const list = useListState({ sort: "part_number" });
  const [creating, setCreating] = useState(false);
  const categories = useCategoryOptions();

  const products = useQuery({
    queryKey: ["products", "list", list.params],
    queryFn: () => api.get<ApiList<Product>>("/products", { query: toQuery(list.params) }),
    placeholderData: (previous) => previous,
  });

  const columns: Column<Product>[] = [
    {
      key: "part",
      header: "Part number",
      sortKey: "part_number",
      cell: (p) => (
        <Link href={`/products/${p.id}`} className="font-mono text-sm font-medium text-ink hover:text-primary hover:underline">{p.part_number}</Link>
      ),
    },
    { key: "description", header: "Description", sortKey: "description", cell: (p) => p.description },
    { key: "category", header: "Category", cell: (p) => p.category?.name ?? <span className="text-muted">—</span> },
    { key: "unit", header: "Unit", cell: (p) => p.unit?.code ?? "—" },
    { key: "barcode", header: "Barcode", cell: (p) => (p.barcode ? <span className="font-mono text-xs">{p.barcode}</span> : "—") },
    { key: "status", header: "Status", cell: (p) => <ActiveBadge active={p.is_active} /> },
  ];

  return (
    <RequirePermission anyOf={[Permission.ProductsView]}>
      <PageHeader
        title="Products"
        description="Spare parts and items the business sells."
        actions={can(Permission.ProductsCreate) && <Button icon={<Plus className="size-4" />} onClick={() => setCreating(true)}>New product</Button>}
      />
      <Card>
        <div className="flex flex-wrap items-center gap-3 border-b border-border p-4">
          <SearchInput value={list.search} onChange={list.setSearch} placeholder="Search part number, description or barcode" />
          <Select aria-label="Filter by category" className="w-52" value={list.filter.category_id ?? ""} onChange={(event) => list.setFilter("category_id", event.target.value)}>
            <option value="">All categories</option>
            {categories.data?.map((category) => <option key={category.id} value={category.id}>{category.name}</option>)}
          </Select>
          <Select aria-label="Filter by status" className="w-40" value={list.filter.is_active ?? ""} onChange={(event) => list.setFilter("is_active", event.target.value)}>
            <option value="">All statuses</option>
            <option value="1">Active</option>
            <option value="0">Inactive</option>
          </Select>
        </div>
        <DataTable
          columns={columns}
          rows={products.data?.data}
          rowKey={(p) => p.id}
          isLoading={products.isPending}
          error={products.error}
          onRetry={() => products.refetch()}
          sort={list.sort}
          onSortChange={list.setSort}
          emptyTitle="No products found"
        />
        <TablePagination pagination={products.data?.meta?.pagination} onPageChange={list.setPage} />
      </Card>
      {creating && <ProductFormDialog product={null} onClose={() => setCreating(false)} />}
    </RequirePermission>
  );
}
