"use client";

import { useQuery } from "@tanstack/react-query";
import Link from "next/link";
import { RequirePermission } from "@/components/layout/require-permission";
import { DataTable, SearchInput, TablePagination, type Column } from "@/components/tables/data-table";
import { Select } from "@/components/ui/form-controls";
import { Card, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiList, PriceListEntry } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { toQuery, useListState } from "@/lib/hooks/use-list-state";
import { useCategoryOptions } from "@/lib/hooks/use-options";
import { formatMoney } from "@/lib/money";
import { Permission } from "@/lib/permissions";
import { priceTypes } from "@/lib/pricing";
import { formatDate } from "@/lib/utils";

export function PriceListView() {
  const { can } = useAuth();
  const list = useListState({ sort: "part_number", filter: { is_active: "1" } });
  const categories = useCategoryOptions();

  const entries = useQuery({
    queryKey: ["price-list", list.params],
    queryFn: () => api.get<ApiList<PriceListEntry>>("/price-list", { query: toQuery(list.params) }),
    placeholderData: (previous) => previous,
  });

  const columns: Column<PriceListEntry>[] = [
    {
      key: "part",
      header: "Part number",
      sortKey: "part_number",
      cell: (entry) =>
        can(Permission.ProductsView) ? (
          <Link href={`/products/${entry.id}`} className="font-mono text-sm font-medium text-ink hover:text-primary hover:underline">{entry.part_number}</Link>
        ) : (
          <span className="font-mono text-sm">{entry.part_number}</span>
        ),
    },
    {
      key: "description",
      header: "Description",
      sortKey: "description",
      cell: (entry) => (
        <span>
          {entry.description}
          {!entry.is_active && <span className="ml-2 text-xs text-muted">(inactive)</span>}
        </span>
      ),
    },
    ...priceTypes.map((type) => ({
      key: type.value,
      header: type.short,
      className: "text-right",
      cell: (entry: PriceListEntry) => {
        const price = entry[type.value];
        return price ? (
          <span className="tabular-nums" title={`Since ${formatDate(price.effective_from)}`}>{formatMoney(price)}</span>
        ) : (
          <span className="text-muted">—</span>
        );
      },
    })),
  ];

  return (
    <RequirePermission anyOf={[Permission.PricesView]}>
      <PageHeader title="Price list" description="Selling prices in force today. Scheduled changes appear on each product." />
      <Card>
        <div className="flex flex-wrap items-center gap-3 border-b border-border p-4">
          <SearchInput value={list.search} onChange={list.setSearch} placeholder="Search part number or description" />
          {can(Permission.ProductsView) && (
            <Select aria-label="Filter by category" className="w-52" value={list.filter.category_id ?? ""} onChange={(event) => list.setFilter("category_id", event.target.value)}>
              <option value="">All categories</option>
              {categories.data?.map((category) => <option key={category.id} value={category.id}>{category.name}</option>)}
            </Select>
          )}
          <Select aria-label="Filter by status" className="w-44" value={list.filter.is_active ?? ""} onChange={(event) => list.setFilter("is_active", event.target.value)}>
            <option value="">All products</option>
            <option value="1">Active products</option>
            <option value="0">Inactive products</option>
          </Select>
        </div>
        <DataTable
          columns={columns}
          rows={entries.data?.data}
          rowKey={(entry) => entry.id}
          isLoading={entries.isPending}
          error={entries.error}
          onRetry={() => entries.refetch()}
          sort={list.sort}
          onSortChange={list.setSort}
          emptyTitle="No products found"
        />
        <TablePagination pagination={entries.data?.meta?.pagination} onPageChange={list.setPage} />
      </Card>
    </RequirePermission>
  );
}
