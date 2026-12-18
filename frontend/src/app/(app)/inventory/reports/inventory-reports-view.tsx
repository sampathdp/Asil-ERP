"use client";

import { useQuery } from "@tanstack/react-query";
import Link from "next/link";
import { useState, type ReactNode } from "react";
import { AdjustmentStatusBadge, MovementTypeBadge, SignedQuantity, TransferStatusBadge } from "@/components/inventory/inventory-badges";
import {
  DateRangeFilter,
  FilterBar,
  LocationFilter,
  MovementTypeFilter,
  TextFilter,
  WarehouseFilter,
} from "@/components/inventory/inventory-filters";
import { RequirePermission } from "@/components/layout/require-permission";
import { DataTable, SearchInput, TablePagination, type Column } from "@/components/tables/data-table";
import { Input, Select } from "@/components/ui/form-controls";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type {
  ApiReport,
  MoneyValue,
  ProductStockReportRow,
  StockAdjustmentReportRow,
  StockBalance,
  StockMovement,
  StockTransferReportRow,
  WarehouseStockReportRow,
} from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { toQuery, useListState } from "@/lib/hooks/use-list-state";
import { adjustmentReasonLabels, adjustmentStatusLabels, transferStatusLabels } from "@/lib/inventory";
import { formatMoney, formatQuantity } from "@/lib/money";
import { Permission } from "@/lib/permissions";
import { cn, formatDate } from "@/lib/utils";

type ReportKey = "current-stock" | "valuation" | "warehouse-stock" | "location-stock" | "movements" | "opening-stock" | "adjustments" | "transfers";

const reports: { key: ReportKey; label: string; description: string; needsCosts?: boolean }[] = [
  { key: "current-stock", label: "Current stock", description: "Per product: on hand in your warehouses, in transit, average cost and value." },
  { key: "warehouse-stock", label: "Warehouse stock", description: "Per warehouse and product, locations summed." },
  { key: "location-stock", label: "Location stock", description: "Per warehouse, location and product." },
  { key: "movements", label: "Stock movements", description: "Every posted movement with totals for the filters." },
  { key: "adjustments", label: "Adjustments", description: "Adjustment lines with reason and posted value." },
  { key: "opening-stock", label: "Opening stock", description: "Posted opening stock movements." },
  { key: "transfers", label: "Transfers", description: "Transfer lines: dispatched, received, short and still in transit." },
  { key: "valuation", label: "Valuation", description: "Inventory value at moving average cost, now or as posted by the end of a past date.", needsCosts: true },
];

export function InventoryReportsView() {
  const { can } = useAuth();
  const available = reports.filter((report) => !report.needsCosts || can(Permission.InventoryViewCosts));
  const [active, setActive] = useState<ReportKey>("current-stock");
  const report = available.find((candidate) => candidate.key === active) ?? available[0];

  return (
    <RequirePermission anyOf={[Permission.InventoryViewReports]}>
      <PageHeader title="Inventory reports" description="Calculated from the stock ledger. Values need the cost permission." />
      <div className="mb-4 flex gap-1 overflow-x-auto rounded-lg border border-border bg-surface p-1" role="tablist" aria-label="Reports">
        {available.map((candidate) => (
          <button
            key={candidate.key}
            type="button"
            role="tab"
            aria-selected={candidate.key === report.key}
            onClick={() => setActive(candidate.key)}
            className={cn(
              "shrink-0 rounded-md px-3 py-1.5 text-sm font-medium whitespace-nowrap",
              candidate.key === report.key ? "bg-primary-soft text-primary" : "text-ink-soft hover:bg-surface-muted",
            )}
          >
            {candidate.label}
          </button>
        ))}
      </div>
      <Card>
        <CardHeader title={report.label} description={report.description} />
        {/* Each report keeps its own filter state; remount on switch. */}
        <ReportBody key={report.key} report={report.key} />
      </Card>
    </RequirePermission>
  );
}

function ReportBody({ report }: { report: ReportKey }) {
  switch (report) {
    case "current-stock":
    case "valuation":
      return <ProductStockReport valuation={report === "valuation"} />;
    case "warehouse-stock":
      return <WarehouseStockReport />;
    case "location-stock":
      return <LocationStockReport />;
    case "movements":
    case "opening-stock":
      return <MovementReport openingOnly={report === "opening-stock"} />;
    case "adjustments":
      return <AdjustmentReport />;
    case "transfers":
      return <TransferReport />;
  }
}

function useReport<Row, Totals>(path: string, list: ReturnType<typeof useListState>) {
  return useQuery({
    queryKey: ["inventory", "reports", path, list.params],
    queryFn: () => api.get<ApiReport<Row, Totals>>(`/inventory-reports/${path}`, { query: toQuery(list.params) }),
    placeholderData: (previous) => previous,
  });
}

function Totals({ items }: { items: { label: string; value: ReactNode }[] }) {
  const shown = items.filter((item) => item.value !== null && item.value !== undefined);
  if (shown.length === 0) return null;
  return (
    <dl className="flex flex-wrap gap-x-8 gap-y-2 border-b border-border bg-surface-muted px-5 py-3 text-sm">
      {shown.map((item) => (
        <div key={item.label}>
          <dt className="text-xs text-muted">{item.label}</dt>
          <dd className="font-semibold text-ink tabular-nums">{item.value}</dd>
        </div>
      ))}
    </dl>
  );
}

const money = (value: MoneyValue | null | undefined) => (value ? formatMoney(value) : null);

const productCell = (product: { part_number: string; description: string } | undefined) => (
  <div>
    <span className="font-mono font-medium">{product?.part_number}</span>
    <p className="text-xs text-muted">{product?.description}</p>
  </div>
);

function ProductStockReport({ valuation }: { valuation: boolean }) {
  const { can } = useAuth();
  const list = useListState({ sort: "part_number" });
  const data = useReport<ProductStockReportRow, { products: number; total_value: MoneyValue | null; as_of: string | null }>(
    valuation ? "valuation" : "current-stock",
    list,
  );
  const showCosts = can(Permission.InventoryViewCosts);
  const asOf = data.data?.meta?.totals.as_of ?? null;

  const columns: Column<ProductStockReportRow>[] = [
    { key: "product", header: "Product", sortKey: "part_number", cell: (row) => productCell(row.product) },
    ...(asOf === null
      ? [
          { key: "on_hand", header: "On hand", className: "text-right", cell: (row: ProductStockReportRow) => <span className="tabular-nums">{row.on_hand === null ? "—" : formatQuantity(row.on_hand)}</span> },
          { key: "transit", header: "In transit", className: "text-right", cell: (row: ProductStockReportRow) => <span className="tabular-nums">{row.in_transit === null ? "—" : formatQuantity(row.in_transit)}</span> },
        ]
      : []),
    {
      key: "total",
      header: "Total",
      className: "text-right",
      cell: (row) => <span className="font-medium tabular-nums whitespace-nowrap">{formatQuantity(row.total_quantity)} {row.product.unit_code}</span>,
    },
    ...(showCosts
      ? [
          { key: "average", header: "Average cost", className: "text-right", cell: (row: ProductStockReportRow) => <span className="tabular-nums whitespace-nowrap">{formatMoney(row.average_unit_cost)}</span> },
          { key: "value", header: "Value", className: "text-right", cell: (row: ProductStockReportRow) => <span className="tabular-nums whitespace-nowrap">{formatMoney(row.value)}</span> },
        ]
      : []),
  ];

  return (
    <>
      <FilterBar>
        <SearchInput value={list.search} onChange={list.setSearch} placeholder="Search part number, description, barcode…" />
        {valuation ? (
          <label className="flex items-center gap-2 text-sm text-ink-soft">
            As posted by the end of
            <Input type="date" aria-label="Valuation date" className="w-40" value={list.filter.as_of ?? ""} onChange={(event) => list.setFilter("as_of", event.target.value)} />
          </label>
        ) : (
          <TextFilter value={list.filter.barcode} onChange={(value) => list.setFilter("barcode", value)} placeholder="Barcode" />
        )}
      </FilterBar>
      <Totals
        items={[
          { label: "Products", value: data.data?.meta?.totals.products },
          { label: asOf ? `Value as of ${formatDate(asOf)}` : "Total value", value: money(data.data?.meta?.totals.total_value) },
        ]}
      />
      <DataTable
        columns={columns}
        rows={data.data?.data}
        rowKey={(row) => row.product.id}
        isLoading={data.isPending}
        error={data.error}
        onRetry={() => data.refetch()}
        sort={list.sort}
        onSortChange={list.setSort}
        emptyTitle="No stock"
      />
      <TablePagination pagination={data.data?.meta?.pagination} onPageChange={list.setPage} />
    </>
  );
}

function WarehouseStockReport() {
  const { can } = useAuth();
  const list = useListState();
  const data = useReport<WarehouseStockReportRow, { rows: number; total_value: MoneyValue | null }>("warehouse-stock", list);
  const showCosts = can(Permission.InventoryViewCosts);
  const columns: Column<WarehouseStockReportRow>[] = [
    { key: "warehouse", header: "Warehouse", cell: (row) => `${row.warehouse.name} (${row.warehouse.code})` },
    { key: "product", header: "Product", cell: (row) => productCell(row.product) },
    { key: "on_hand", header: "On hand", className: "text-right", cell: (row) => <span className="tabular-nums whitespace-nowrap">{formatQuantity(row.quantity_on_hand)} {row.product.unit_code}</span> },
    ...(showCosts
      ? [
          { key: "average", header: "Average cost", className: "text-right", cell: (row: WarehouseStockReportRow) => <span className="tabular-nums">{formatMoney(row.average_unit_cost)}</span> },
          { key: "value", header: "Value", className: "text-right", cell: (row: WarehouseStockReportRow) => <span className="tabular-nums">{formatMoney(row.value)}</span> },
        ]
      : []),
  ];
  return (
    <>
      <FilterBar>
        <WarehouseFilter value={list.filter.warehouse_id} onChange={(value) => list.setFilter("warehouse_id", value)} />
        <TextFilter value={list.filter.part_number} onChange={(value) => list.setFilter("part_number", value)} placeholder="Part number" />
        <TextFilter value={list.filter.barcode} onChange={(value) => list.setFilter("barcode", value)} placeholder="Barcode" />
      </FilterBar>
      <Totals items={[{ label: "Rows", value: data.data?.meta?.totals.rows }, { label: "Total value", value: money(data.data?.meta?.totals.total_value) }]} />
      <DataTable
        columns={columns}
        rows={data.data?.data}
        rowKey={(row) => `${row.warehouse.id}-${row.product.id}`}
        isLoading={data.isPending}
        error={data.error}
        onRetry={() => data.refetch()}
        emptyTitle="No stock"
      />
      <TablePagination pagination={data.data?.meta?.pagination} onPageChange={list.setPage} />
    </>
  );
}

function LocationStockReport() {
  const { can } = useAuth();
  const list = useListState({ sort: "warehouse" });
  const data = useReport<StockBalance, never>("location-stock", list);
  const showCosts = can(Permission.InventoryViewCosts);
  const columns: Column<StockBalance>[] = [
    { key: "warehouse", header: "Warehouse", sortKey: "warehouse", cell: (row) => row.warehouse?.code ?? "—" },
    { key: "location", header: "Location", cell: (row) => (row.location ? `${row.location.code} — ${row.location.name}` : <span className="text-muted">Whole warehouse</span>) },
    { key: "product", header: "Product", sortKey: "part_number", cell: (row) => productCell(row.product) },
    { key: "on_hand", header: "On hand", sortKey: "quantity", className: "text-right", cell: (row) => <span className="tabular-nums whitespace-nowrap">{formatQuantity(row.quantity_on_hand)} {row.product?.unit_code}</span> },
    ...(showCosts ? [{ key: "value", header: "Value", className: "text-right", cell: (row: StockBalance) => <span className="tabular-nums">{formatMoney(row.value)}</span> }] : []),
  ];
  return (
    <>
      <FilterBar>
        <WarehouseFilter
          value={list.filter.warehouse_id}
          onChange={(value) => {
            list.setFilter("warehouse_id", value);
            list.setFilter("location_id", undefined);
          }}
        />
        <LocationFilter warehouseId={list.filter.warehouse_id} value={list.filter.location_id} onChange={(value) => list.setFilter("location_id", value)} />
        <TextFilter value={list.filter.part_number} onChange={(value) => list.setFilter("part_number", value)} placeholder="Part number" />
      </FilterBar>
      <DataTable
        columns={columns}
        rows={data.data?.data}
        rowKey={(row) => row.id}
        isLoading={data.isPending}
        error={data.error}
        onRetry={() => data.refetch()}
        sort={list.sort}
        onSortChange={list.setSort}
        emptyTitle="No stock"
      />
      <TablePagination pagination={data.data?.meta?.pagination} onPageChange={list.setPage} />
    </>
  );
}

function MovementReport({ openingOnly }: { openingOnly: boolean }) {
  const { can } = useAuth();
  const list = useListState({ sort: "-posted_at" });
  const data = useReport<StockMovement, { rows: number; quantity_in: string | null; quantity_out: string | null; value_in: MoneyValue | null; value_out: MoneyValue | null }>(
    openingOnly ? "opening-stock" : "movements",
    list,
  );
  const showCosts = can(Permission.InventoryViewCosts);
  const totals = data.data?.meta?.totals;
  const columns: Column<StockMovement>[] = [
    { key: "date", header: "Date", sortKey: "transaction_date", cell: (row) => <span className="whitespace-nowrap">{formatDate(row.transaction_date)}</span> },
    {
      key: "reference",
      header: "Reference",
      cell: (row) =>
        can(Permission.InventoryViewLedger) ? (
          <Link href={`/inventory/postings/${row.posting_id}`} className="font-mono text-primary hover:underline">{row.reference_number}</Link>
        ) : (
          <span className="font-mono">{row.reference_number}</span>
        ),
    },
    ...(openingOnly ? [] : [{ key: "type", header: "Movement", cell: (row: StockMovement) => <MovementTypeBadge type={row.movement_type} label={row.movement_type_label} /> }]),
    { key: "product", header: "Product", cell: (row) => productCell(row.product) },
    { key: "warehouse", header: "Warehouse", cell: (row) => `${row.warehouse?.code ?? ""}${row.location ? ` · ${row.location.code}` : ""}` },
    { key: "quantity", header: "Quantity", className: "text-right", cell: (row) => <SignedQuantity quantityIn={row.quantity_in} quantityOut={row.quantity_out} unit={row.product?.unit_code} /> },
    ...(showCosts ? [{ key: "value", header: "Value", className: "text-right", cell: (row: StockMovement) => <span className="tabular-nums whitespace-nowrap">{formatMoney(row.total_value)}</span> }] : []),
  ];
  return (
    <>
      <FilterBar>
        <SearchInput value={list.search} onChange={list.setSearch} placeholder="Search product or reference…" />
        <WarehouseFilter value={list.filter.warehouse_id} onChange={(value) => list.setFilter("warehouse_id", value)} />
        {!openingOnly && <MovementTypeFilter value={list.filter.movement_type} onChange={(value) => list.setFilter("movement_type", value)} />}
        <TextFilter value={list.filter.part_number} onChange={(value) => list.setFilter("part_number", value)} placeholder="Part number" />
        <TextFilter value={list.filter.reference} onChange={(value) => list.setFilter("reference", value)} placeholder="Reference" />
        <DateRangeFilter
          from={list.filter.date_from}
          to={list.filter.date_to}
          onFromChange={(value) => list.setFilter("date_from", value)}
          onToChange={(value) => list.setFilter("date_to", value)}
        />
      </FilterBar>
      <Totals
        items={[
          { label: "Movements", value: totals?.rows },
          { label: "Quantity in", value: totals?.quantity_in ? formatQuantity(totals.quantity_in) : null },
          { label: "Quantity out", value: totals?.quantity_out ? formatQuantity(totals.quantity_out) : null },
          { label: "Value in", value: money(totals?.value_in) },
          { label: "Value out", value: money(totals?.value_out) },
        ]}
      />
      {totals && totals.quantity_in === null && (
        <p className="border-b border-border px-5 py-2 text-xs text-muted">Quantity totals appear when the report is filtered to one part number (units differ between products).</p>
      )}
      <DataTable
        columns={columns}
        rows={data.data?.data}
        rowKey={(row) => row.id}
        isLoading={data.isPending}
        error={data.error}
        onRetry={() => data.refetch()}
        sort={list.sort}
        onSortChange={list.setSort}
        emptyTitle="No movements"
      />
      <TablePagination pagination={data.data?.meta?.pagination} onPageChange={list.setPage} />
    </>
  );
}

function AdjustmentReport() {
  const { can } = useAuth();
  const list = useListState({ sort: "-transaction_date" });
  const data = useReport<StockAdjustmentReportRow, { rows: number; increase_value: MoneyValue | null; decrease_value: MoneyValue | null }>("adjustments", list);
  const showCosts = can(Permission.InventoryViewCosts);
  const totals = data.data?.meta?.totals;
  const columns: Column<StockAdjustmentReportRow>[] = [
    { key: "date", header: "Date", sortKey: "transaction_date", cell: (row) => <span className="whitespace-nowrap">{formatDate(row.adjustment.transaction_date)}</span> },
    {
      key: "number",
      header: "Adjustment",
      cell: (row) => <Link href={`/stock-adjustments/${row.adjustment.id}`} className="font-mono text-primary hover:underline">{row.adjustment.number}</Link>,
    },
    { key: "status", header: "Status", cell: (row) => <AdjustmentStatusBadge status={row.adjustment.status as keyof typeof adjustmentStatusLabels} /> },
    { key: "reason", header: "Reason", cell: (row) => row.adjustment.reason_label },
    { key: "warehouse", header: "Warehouse", cell: (row) => row.warehouse.code },
    { key: "product", header: "Product", cell: (row) => productCell(row.product) },
    {
      key: "quantity",
      header: "Quantity",
      className: "text-right",
      cell: (row) => (
        <span className={cn("tabular-nums whitespace-nowrap", row.direction === "increase" ? "text-success" : "text-danger")}>
          {row.direction === "increase" ? "+" : "−"}
          {formatQuantity(row.quantity)} {row.product.unit_code}
        </span>
      ),
    },
    ...(showCosts ? [{ key: "value", header: "Posted value", className: "text-right", cell: (row: StockAdjustmentReportRow) => <span className="tabular-nums">{formatMoney(row.posted_value)}</span> }] : []),
  ];
  return (
    <>
      <FilterBar>
        <WarehouseFilter value={list.filter.warehouse_id} onChange={(value) => list.setFilter("warehouse_id", value)} />
        <Select aria-label="Filter by status" className="w-full sm:w-44" value={list.filter.status ?? ""} onChange={(event) => list.setFilter("status", event.target.value)}>
          <option value="">Posted (default)</option>
          {Object.entries(adjustmentStatusLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
        </Select>
        <Select aria-label="Filter by reason" className="w-full sm:w-48" value={list.filter.reason ?? ""} onChange={(event) => list.setFilter("reason", event.target.value)}>
          <option value="">All reasons</option>
          {Object.entries(adjustmentReasonLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
        </Select>
        <TextFilter value={list.filter.part_number} onChange={(value) => list.setFilter("part_number", value)} placeholder="Part number" />
        <DateRangeFilter
          from={list.filter.date_from}
          to={list.filter.date_to}
          onFromChange={(value) => list.setFilter("date_from", value)}
          onToChange={(value) => list.setFilter("date_to", value)}
        />
      </FilterBar>
      <Totals
        items={[
          { label: "Lines", value: totals?.rows },
          { label: "Value added", value: money(totals?.increase_value) },
          { label: "Value removed", value: money(totals?.decrease_value) },
        ]}
      />
      <DataTable
        columns={columns}
        rows={data.data?.data}
        rowKey={(row) => row.line_id}
        isLoading={data.isPending}
        error={data.error}
        onRetry={() => data.refetch()}
        sort={list.sort}
        onSortChange={list.setSort}
        emptyTitle="No adjustments"
      />
      <TablePagination pagination={data.data?.meta?.pagination} onPageChange={list.setPage} />
    </>
  );
}

function TransferReport() {
  const { can } = useAuth();
  const list = useListState({ sort: "-transaction_date" });
  const data = useReport<StockTransferReportRow, { rows: number; in_transit_value: MoneyValue | null }>("transfers", list);
  const showCosts = can(Permission.InventoryViewCosts);
  const totals = data.data?.meta?.totals;
  const columns: Column<StockTransferReportRow>[] = [
    { key: "date", header: "Date", sortKey: "transaction_date", cell: (row) => <span className="whitespace-nowrap">{formatDate(row.transfer.transaction_date)}</span> },
    { key: "number", header: "Transfer", cell: (row) => <Link href={`/stock-transfers/${row.transfer.id}`} className="font-mono text-primary hover:underline">{row.transfer.number}</Link> },
    { key: "status", header: "Status", cell: (row) => <TransferStatusBadge status={row.transfer.status as keyof typeof transferStatusLabels} /> },
    { key: "route", header: "From → to", cell: (row) => <span className="whitespace-nowrap">{row.source_warehouse.code} → {row.destination_warehouse.code}</span> },
    { key: "product", header: "Product", cell: (row) => productCell(row.product) },
    { key: "quantity", header: "Quantity", className: "text-right", cell: (row) => <span className="tabular-nums">{formatQuantity(row.quantity)}</span> },
    { key: "received", header: "Received", className: "text-right", cell: (row) => <span className="tabular-nums">{formatQuantity(row.received_quantity)}</span> },
    { key: "lost", header: "Short", className: "text-right", cell: (row) => <span className="tabular-nums">{formatQuantity(row.lost_quantity)}</span> },
    { key: "outstanding", header: "In transit", className: "text-right", cell: (row) => <span className="font-medium tabular-nums">{formatQuantity(row.outstanding_quantity)}</span> },
    ...(showCosts ? [{ key: "value", header: "In-transit value", className: "text-right", cell: (row: StockTransferReportRow) => <span className="tabular-nums">{formatMoney(row.in_transit_value)}</span> }] : []),
  ];
  return (
    <>
      <FilterBar>
        <WarehouseFilter value={list.filter.source_warehouse_id} onChange={(value) => list.setFilter("source_warehouse_id", value)} label="Filter by source" allLabel="Any source" />
        <WarehouseFilter value={list.filter.destination_warehouse_id} onChange={(value) => list.setFilter("destination_warehouse_id", value)} label="Filter by destination" allLabel="Any destination" />
        <Select aria-label="Filter by status" className="w-full sm:w-48" value={list.filter.status ?? ""} onChange={(event) => list.setFilter("status", event.target.value)}>
          <option value="">All statuses</option>
          {Object.entries(transferStatusLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
        </Select>
        <TextFilter value={list.filter.part_number} onChange={(value) => list.setFilter("part_number", value)} placeholder="Part number" />
        <DateRangeFilter
          from={list.filter.date_from}
          to={list.filter.date_to}
          onFromChange={(value) => list.setFilter("date_from", value)}
          onToChange={(value) => list.setFilter("date_to", value)}
        />
      </FilterBar>
      <Totals items={[{ label: "Lines", value: totals?.rows }, { label: "Value in transit", value: money(totals?.in_transit_value) }]} />
      <DataTable
        columns={columns}
        rows={data.data?.data}
        rowKey={(row) => row.line_id}
        isLoading={data.isPending}
        error={data.error}
        onRetry={() => data.refetch()}
        sort={list.sort}
        onSortChange={list.setSort}
        emptyTitle="No transfers"
      />
      <TablePagination pagination={data.data?.meta?.pagination} onPageChange={list.setPage} />
    </>
  );
}
