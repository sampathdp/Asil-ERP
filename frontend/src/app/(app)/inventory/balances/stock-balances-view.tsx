"use client";

import { useQuery } from "@tanstack/react-query";
import Link from "next/link";
import {
  FilterBar,
  LocationFilter,
  TextFilter,
  WarehouseFilter,
} from "@/components/inventory/inventory-filters";
import { RequirePermission } from "@/components/layout/require-permission";
import { DataTable, SearchInput, TablePagination, type Column } from "@/components/tables/data-table";
import { Checkbox } from "@/components/ui/form-controls";
import { Card, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiList, StockBalance } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { toQuery, useListState } from "@/lib/hooks/use-list-state";
import { formatMoney, formatQuantity } from "@/lib/money";
import { Permission } from "@/lib/permissions";
import { formatDateTime } from "@/lib/utils";

export function StockBalancesView({ initialWarehouseId }: { initialWarehouseId?: string }) {
  return (
    <RequirePermission anyOf={[Permission.InventoryView]}>
      <BalancesContent initialWarehouseId={initialWarehouseId} />
    </RequirePermission>
  );
}

function BalancesContent({ initialWarehouseId }: { initialWarehouseId?: string }) {
  const { can } = useAuth();
  const list = useListState({ sort: "part_number", filter: initialWarehouseId ? { warehouse_id: initialWarehouseId } : {} });
  const balances = useQuery({
    queryKey: ["inventory", "balances", list.params],
    queryFn: () => api.get<ApiList<StockBalance>>("/stock-balances", { query: toQuery(list.params) }),
    placeholderData: (previous) => previous,
  });
  const showCosts = can(Permission.InventoryViewCosts);
  const ledger = can(Permission.InventoryViewLedger);

  const columns: Column<StockBalance>[] = [
    {
      key: "product",
      header: "Product",
      sortKey: "part_number",
      cell: (row) => (
        <div>
          {ledger ? (
            <Link href={`/inventory/ledger?product=${row.product?.id}&warehouse=${row.warehouse?.id}`} className="font-mono font-medium text-ink hover:text-primary hover:underline">
              {row.product?.part_number}
            </Link>
          ) : (
            <span className="font-mono font-medium">{row.product?.part_number}</span>
          )}
          <p className="text-xs text-muted">{row.product?.description}</p>
        </div>
      ),
    },
    { key: "warehouse", header: "Warehouse", sortKey: "warehouse", cell: (row) => (row.warehouse ? `${row.warehouse.name} (${row.warehouse.code})` : "—") },
    { key: "location", header: "Location", cell: (row) => (row.location ? `${row.location.code} — ${row.location.name}` : <span className="text-muted">Whole warehouse</span>) },
    {
      key: "on_hand",
      header: "On hand",
      sortKey: "quantity",
      className: "text-right",
      cell: (row) => <span className="tabular-nums whitespace-nowrap">{formatQuantity(row.quantity_on_hand)} {row.product?.unit_code}</span>,
    },
    {
      key: "available",
      header: "Available",
      className: "text-right",
      cell: (row) => <span className="tabular-nums whitespace-nowrap">{formatQuantity(row.available_quantity)}</span>,
    },
    ...(showCosts
      ? [
          { key: "average", header: "Average cost", className: "text-right", cell: (row: StockBalance) => <span className="tabular-nums whitespace-nowrap">{formatMoney(row.average_unit_cost)}</span> },
          { key: "value", header: "Value", className: "text-right", cell: (row: StockBalance) => <span className="tabular-nums whitespace-nowrap">{formatMoney(row.value)}</span> },
        ]
      : []),
    { key: "updated", header: "Last movement", sortKey: "updated_at", cell: (row) => <span className="whitespace-nowrap text-muted">{formatDateTime(row.updated_at)}</span> },
  ];

  return (
    <>
      <PageHeader
        title="Stock on hand"
        description="Quantities per product, warehouse and location, kept in step with the stock ledger. Average cost is one moving average per product across all warehouses."
      />
      <Card>
        <FilterBar>
          <SearchInput value={list.search} onChange={list.setSearch} placeholder="Search part number, description, barcode…" />
          <WarehouseFilter
            value={list.filter.warehouse_id}
            onChange={(value) => {
              list.setFilter("warehouse_id", value);
              list.setFilter("location_id", undefined);
            }}
          />
          <LocationFilter warehouseId={list.filter.warehouse_id} value={list.filter.location_id} onChange={(value) => list.setFilter("location_id", value)} />
          <TextFilter value={list.filter.part_number} onChange={(value) => list.setFilter("part_number", value)} placeholder="Part number" />
          <TextFilter value={list.filter.barcode} onChange={(value) => list.setFilter("barcode", value)} placeholder="Barcode" />
          <label className="flex items-center gap-2 text-sm text-ink-soft">
            <Checkbox checked={list.filter.include_empty === "1"} onChange={(event) => list.setFilter("include_empty", event.target.checked ? "1" : undefined)} />
            Include zero balances
          </label>
        </FilterBar>
        <DataTable
          columns={columns}
          rows={balances.data?.data}
          rowKey={(row) => row.id}
          isLoading={balances.isPending}
          error={balances.error}
          onRetry={() => balances.refetch()}
          sort={list.sort}
          onSortChange={list.setSort}
          emptyTitle="No stock found"
          emptyDescription="Stock appears here once opening stock, adjustments or transfers are posted."
        />
        <TablePagination pagination={balances.data?.meta?.pagination} onPageChange={list.setPage} />
      </Card>
    </>
  );
}
