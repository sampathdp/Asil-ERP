"use client";

import { useQuery } from "@tanstack/react-query";
import type { ReactNode } from "react";
import { SearchInput } from "@/components/tables/data-table";
import { Input, Select } from "@/components/ui/form-controls";
import { api } from "@/lib/api/client";
import type { ApiItem, InventorySummary } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { useWarehouseOptions } from "@/lib/hooks/use-options";
import { movementTypeLabels } from "@/lib/inventory";
import { Permission } from "@/lib/permissions";
import { flattenLocations, useWarehouseLocations } from "@/app/(app)/warehouses/[id]/warehouse-locations";

export interface WarehouseOption {
  id: string;
  code: string;
  name: string;
  is_active?: boolean;
}

/**
 * Warehouses the user may work with in inventory screens: the user's
 * warehouse scope from the inventory summary (branch-bound users see their
 * branch only).
 */
export function useInventoryWarehouses() {
  const { can } = useAuth();
  return useQuery({
    queryKey: ["inventory", "summary"],
    queryFn: () => api.get<ApiItem<InventorySummary>>("/inventory/summary").then((response) => response.data),
    enabled: can(Permission.InventoryView),
    staleTime: 30_000,
    select: (summary): WarehouseOption[] => summary.warehouses.map(({ id, code, name }) => ({ id, code, name })),
  });
}

/** All warehouses of the organisation (needs warehouses.view), e.g. a transfer destination; falls back to the user's scope. */
export function useAllWarehouses(): { data: WarehouseOption[] | undefined; isPending: boolean } {
  const { can } = useAuth();
  const all = useWarehouseOptions();
  const scoped = useInventoryWarehouses();
  return can(Permission.WarehousesView)
    ? { data: all.data?.map(({ id, code, name, is_active }) => ({ id, code, name, is_active })), isPending: all.isPending }
    : { data: scoped.data, isPending: scoped.isPending };
}

export function WarehouseFilter({
  value,
  onChange,
  label = "Filter by warehouse",
  allLabel = "All warehouses",
}: {
  value: string | undefined;
  onChange: (value: string) => void;
  label?: string;
  allLabel?: string;
}) {
  const warehouses = useInventoryWarehouses();
  return (
    <Select aria-label={label} className="w-full sm:w-56" value={value ?? ""} onChange={(event) => onChange(event.target.value)}>
      <option value="">{allLabel}</option>
      {warehouses.data?.map((warehouse) => (
        <option key={warehouse.id} value={warehouse.id}>
          {warehouse.name} ({warehouse.code})
        </option>
      ))}
    </Select>
  );
}

/** Locations of the chosen warehouse; hidden without a warehouse or without warehouses.view. */
export function LocationFilter({ warehouseId, value, onChange }: { warehouseId: string | undefined; value: string | undefined; onChange: (value: string) => void }) {
  const { can } = useAuth();
  const locations = useWarehouseLocations(can(Permission.WarehousesView) ? warehouseId : undefined);
  if (!warehouseId || !can(Permission.WarehousesView)) return null;
  return (
    <Select aria-label="Filter by location" className="w-full sm:w-48" value={value ?? ""} onChange={(event) => onChange(event.target.value)}>
      <option value="">All locations</option>
      {flattenLocations(locations.data ?? []).map(({ location, depth }) => (
        <option key={location.id} value={location.id}>{`${"  ".repeat(depth)}${location.code} — ${location.name}`}</option>
      ))}
    </Select>
  );
}

export function MovementTypeFilter({ value, onChange }: { value: string | undefined; onChange: (value: string) => void }) {
  return (
    <Select aria-label="Filter by movement type" className="w-full sm:w-52" value={value ?? ""} onChange={(event) => onChange(event.target.value)}>
      <option value="">All movement types</option>
      {Object.entries(movementTypeLabels).map(([type, label]) => (
        <option key={type} value={type}>{label}</option>
      ))}
    </Select>
  );
}

/** Text filter applied after typing stops (part number, barcode, reference). */
export function TextFilter({ value, onChange, placeholder }: { value: string | undefined; onChange: (value: string) => void; placeholder: string }) {
  return <SearchInput value={value ?? ""} onChange={onChange} placeholder={placeholder} />;
}

export function DateRangeFilter({
  from,
  to,
  onFromChange,
  onToChange,
}: {
  from: string | undefined;
  to: string | undefined;
  onFromChange: (value: string) => void;
  onToChange: (value: string) => void;
}) {
  return (
    <div className="flex items-center gap-2">
      <Input type="date" aria-label="From date" className="w-40" value={from ?? ""} onChange={(event) => onFromChange(event.target.value)} />
      <span className="text-sm text-muted">to</span>
      <Input type="date" aria-label="To date" className="w-40" value={to ?? ""} onChange={(event) => onToChange(event.target.value)} />
    </div>
  );
}

/** Wraps a row of filters above a table. */
export function FilterBar({ children }: { children: ReactNode }) {
  return <div className="flex flex-wrap items-center gap-3 border-b border-border p-4">{children}</div>;
}
