"use client";

import { useQuery } from "@tanstack/react-query";
import { X } from "lucide-react";
import Link from "next/link";
import {
  DateRangeFilter,
  FilterBar,
  LocationFilter,
  MovementTypeFilter,
  TextFilter,
  WarehouseFilter,
} from "@/components/inventory/inventory-filters";
import { MovementTypeBadge, SignedQuantity } from "@/components/inventory/inventory-badges";
import { RequirePermission } from "@/components/layout/require-permission";
import { DataTable, SearchInput, TablePagination, type Column } from "@/components/tables/data-table";
import { Button } from "@/components/ui/button";
import { Card, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiList, StockMovement } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { toQuery, useListState } from "@/lib/hooks/use-list-state";
import { formatMoney, formatQuantity } from "@/lib/money";
import { Permission } from "@/lib/permissions";
import { formatDate, formatDateTime } from "@/lib/utils";

export function StockLedgerView({ initialFilter = {} }: { initialFilter?: Record<string, string | undefined> }) {
  return (
    <RequirePermission anyOf={[Permission.InventoryViewLedger]}>
      <LedgerContent initialFilter={initialFilter} />
    </RequirePermission>
  );
}

function LedgerContent({ initialFilter }: { initialFilter: Record<string, string | undefined> }) {
  const { can } = useAuth();
  const defaults = Object.fromEntries(Object.entries(initialFilter).filter((entry): entry is [string, string] => typeof entry[1] === "string"));
  const list = useListState({ sort: "-posted_at", filter: defaults });
  const movements = useQuery({
    queryKey: ["inventory", "movements", list.params],
    queryFn: () => api.get<ApiList<StockMovement>>("/stock-movements", { query: toQuery(list.params) }),
    placeholderData: (previous) => previous,
  });
  const showCosts = can(Permission.InventoryViewCosts);
  const productFilter = list.filter.product_id;

  const columns: Column<StockMovement>[] = [
    {
      key: "date",
      header: "Date",
      sortKey: "transaction_date",
      cell: (row) => (
        <div className="whitespace-nowrap">
          {formatDate(row.transaction_date)}
          <p className="text-xs text-muted">Posted {formatDateTime(row.posted_at)}</p>
        </div>
      ),
    },
    {
      key: "reference",
      header: "Reference",
      cell: (row) => (
        <Link href={`/inventory/postings/${row.posting_id}`} className="font-mono text-sm font-medium text-ink hover:text-primary hover:underline">
          {row.reference_number}
        </Link>
      ),
    },
    { key: "type", header: "Movement", cell: (row) => <MovementTypeBadge type={row.movement_type} label={row.movement_type_label} /> },
    {
      key: "product",
      header: "Product",
      cell: (row) => (
        <div>
          <button
            type="button"
            className="font-mono font-medium text-ink hover:text-primary hover:underline"
            onClick={() => list.setFilter("product_id", row.product?.id)}
            title="Show only this product"
          >
            {row.product?.part_number}
          </button>
          <p className="text-xs text-muted">{row.product?.description}</p>
        </div>
      ),
    },
    {
      key: "warehouse",
      header: "Warehouse / location",
      cell: (row) => (
        <div className="whitespace-nowrap">
          {row.warehouse?.code}
          {row.location && <span className="text-muted"> · {row.location.code}</span>}
        </div>
      ),
    },
    {
      key: "quantity",
      header: "Quantity",
      className: "text-right",
      cell: (row) => <SignedQuantity quantityIn={row.quantity_in} quantityOut={row.quantity_out} unit={row.product?.unit_code} />,
    },
    {
      key: "balance",
      header: "Balance after",
      className: "text-right",
      cell: (row) => <span className="tabular-nums">{row.balance_quantity_after === null ? "—" : formatQuantity(row.balance_quantity_after)}</span>,
    },
    ...(showCosts
      ? [
          { key: "cost", header: "Unit cost", className: "text-right", cell: (row: StockMovement) => <span className="tabular-nums whitespace-nowrap">{formatMoney(row.unit_cost)}</span> },
          { key: "value", header: "Value", className: "text-right", cell: (row: StockMovement) => <span className="tabular-nums whitespace-nowrap">{formatMoney(row.total_value)}</span> },
        ]
      : []),
    { key: "by", header: "Posted by", cell: (row) => row.posted_by?.name ?? "—" },
  ];

  return (
    <>
      <PageHeader
        title="Stock ledger"
        description="Every posted stock movement, newest first. Posted movements are permanent: corrections are made by reversal or a new adjustment."
      />
      <Card>
        <FilterBar>
          <SearchInput value={list.search} onChange={list.setSearch} placeholder="Search product or reference…" />
          <WarehouseFilter
            value={list.filter.warehouse_id}
            onChange={(value) => {
              list.setFilter("warehouse_id", value);
              list.setFilter("location_id", undefined);
            }}
          />
          <LocationFilter warehouseId={list.filter.warehouse_id} value={list.filter.location_id} onChange={(value) => list.setFilter("location_id", value)} />
          <MovementTypeFilter value={list.filter.movement_type} onChange={(value) => list.setFilter("movement_type", value)} />
          <TextFilter value={list.filter.part_number} onChange={(value) => list.setFilter("part_number", value)} placeholder="Part number" />
          <TextFilter value={list.filter.barcode} onChange={(value) => list.setFilter("barcode", value)} placeholder="Barcode" />
          <TextFilter value={list.filter.reference} onChange={(value) => list.setFilter("reference", value)} placeholder="Reference (e.g. ADJ-2026)" />
          <DateRangeFilter
            from={list.filter.date_from}
            to={list.filter.date_to}
            onFromChange={(value) => list.setFilter("date_from", value)}
            onToChange={(value) => list.setFilter("date_to", value)}
          />
          {productFilter && (
            <Button variant="secondary" size="sm" icon={<X className="size-4" />} onClick={() => list.setFilter("product_id", undefined)}>
              One product only
            </Button>
          )}
        </FilterBar>
        <DataTable
          columns={columns}
          rows={movements.data?.data}
          rowKey={(row) => row.id}
          isLoading={movements.isPending}
          error={movements.error}
          onRetry={() => movements.refetch()}
          sort={list.sort}
          onSortChange={list.setSort}
          emptyTitle="No movements match"
        />
        <TablePagination pagination={movements.data?.meta?.pagination} onPageChange={list.setPage} />
      </Card>
    </>
  );
}
