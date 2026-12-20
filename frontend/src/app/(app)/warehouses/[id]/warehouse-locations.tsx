"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { Pencil, Plus } from "lucide-react";
import { useState } from "react";
import { useForm } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { ActiveBadge } from "@/components/master-data/status";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Checkbox, Field, Input, Select } from "@/components/ui/form-controls";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, CardHeader } from "@/components/ui/surface";
import { api, newIdempotencyKey } from "@/lib/api/client";
import type { ApiItem, ApiList, LocationType, WarehouseLocation } from "@/lib/api/types";
import { applyApiErrors, emptyToNull } from "@/lib/forms";

export const locationTypes: { value: LocationType; label: string }[] = [
  { value: "zone", label: "Zone" },
  { value: "aisle", label: "Aisle" },
  { value: "rack", label: "Rack" },
  { value: "shelf", label: "Shelf" },
  { value: "bin", label: "Bin" },
];

export interface LocationNode {
  location: WarehouseLocation;
  depth: number;
}

/** Flattens the parent/child list into display order (each parent followed by its children). */
export function flattenLocations(locations: WarehouseLocation[]): LocationNode[] {
  const byParent = new Map<string | null, WarehouseLocation[]>();
  for (const location of locations) {
    const key = location.parent_id ?? null;
    byParent.set(key, [...(byParent.get(key) ?? []), location]);
  }
  const ids = new Set(locations.map((location) => location.id));
  const result: LocationNode[] = [];
  const visit = (parent: string | null, depth: number) => {
    for (const location of byParent.get(parent) ?? []) {
      result.push({ location, depth });
      visit(location.id, depth + 1);
    }
  };
  visit(null, 0);
  // Orphans (parent not in the list) are shown at the top level rather than hidden.
  for (const location of locations) {
    if (location.parent_id && !ids.has(location.parent_id)) {
      result.push({ location, depth: 0 });
      visit(location.id, 1);
    }
  }
  return result;
}

export function useWarehouseLocations(warehouseId: string | undefined) {
  return useQuery({
    queryKey: ["warehouses", "detail", warehouseId, "locations"],
    queryFn: () => api.get<ApiList<WarehouseLocation>>(`/warehouses/${warehouseId}/locations`).then((r) => r.data),
    enabled: warehouseId !== undefined,
  });
}

export function WarehouseLocationsCard({ warehouseId, canManage }: { warehouseId: string; canManage: boolean }) {
  const [editing, setEditing] = useState<WarehouseLocation | "new" | null>(null);
  const locations = useWarehouseLocations(warehouseId);

  return (
    <Card>
      <CardHeader
        title="Stock locations"
        description="Zones, aisles, racks, shelves and bins inside this warehouse."
        actions={canManage && <Button size="sm" icon={<Plus className="size-4" />} onClick={() => setEditing("new")}>New location</Button>}
      />
      {locations.isPending ? (
        <Spinner label="Loading locations" />
      ) : locations.error ? (
        <ErrorState error={locations.error} onRetry={() => locations.refetch()} />
      ) : locations.data.length === 0 ? (
        <p className="px-5 py-6 text-sm text-muted">No locations yet. Stock can still be recorded against the warehouse as a whole.</p>
      ) : (
        <ul className="divide-y divide-border">
          {flattenLocations(locations.data).map(({ location, depth }) => (
            <li key={location.id} className="flex items-center justify-between gap-3 py-2 pr-5" style={{ paddingLeft: `${1.25 + depth * 1.25}rem` }}>
              <div className="min-w-0">
                <span className="font-mono text-xs">{location.code}</span>
                <span className="ml-2 text-sm font-medium">{location.name}</span>
                <span className="ml-2 text-xs text-muted">{location.type_label}</span>
              </div>
              <div className="flex items-center gap-2">
                {location.is_saleable === false && <span className="rounded-full bg-warning-soft px-2 py-0.5 text-xs text-warning">Not saleable</span>}
                <ActiveBadge active={location.is_active} />
                {canManage && (
                  <Button variant="ghost" size="sm" icon={<Pencil className="size-4" />} onClick={() => setEditing(location)} aria-label={`Edit ${location.name}`} />
                )}
              </div>
            </li>
          ))}
        </ul>
      )}
      {editing && locations.data && (
        <LocationFormDialog
          warehouseId={warehouseId}
          location={editing === "new" ? null : editing}
          locations={locations.data}
          onClose={() => setEditing(null)}
        />
      )}
    </Card>
  );
}

const schema = z.object({
  code: z.string().trim().toUpperCase().regex(/^[A-Z0-9\-.]{1,30}$/, "1-30 letters, digits, dashes or dots."),
  name: z.string().trim().min(1, "Enter a name.").max(100),
  type: z.enum(["zone", "aisle", "rack", "shelf", "bin"]),
  parent_id: z.string(),
  is_active: z.boolean(),
  is_saleable: z.boolean(),
});
type Values = z.infer<typeof schema>;

function LocationFormDialog({
  warehouseId,
  location,
  locations,
  onClose,
}: {
  warehouseId: string;
  location: WarehouseLocation | null;
  locations: WarehouseLocation[];
  onClose: () => void;
}) {
  const isCreate = location === null;
  const queryClient = useQueryClient();
  const [idempotencyKey] = useState(newIdempotencyKey);
  const form = useForm<Values>({
    resolver: zodResolver(schema),
    defaultValues: {
      code: location?.code ?? "",
      name: location?.name ?? "",
      type: location?.type ?? "zone",
      parent_id: location?.parent_id ?? "",
      is_active: location?.is_active ?? true,
      is_saleable: location?.is_saleable ?? true,
    },
  });
  const { errors, isSubmitting } = form.formState;
  const parents = flattenLocations(locations).filter(({ location: option }) => option.id !== location?.id);

  const onSubmit = form.handleSubmit(async (values) => {
    const payload = { ...values, parent_id: emptyToNull(values.parent_id) };
    try {
      const response = isCreate
        ? await api.post<ApiItem<WarehouseLocation>>(`/warehouses/${warehouseId}/locations`, payload, { idempotencyKey })
        : await api.put<ApiItem<WarehouseLocation>>(`/warehouses/${warehouseId}/locations/${location.id}`, payload);
      toast.success(response.message ?? "Saved.");
      void queryClient.invalidateQueries({ queryKey: ["warehouses", "detail", warehouseId] });
      onClose();
    } catch (error) {
      applyApiErrors(error, form.setError, ["code", "name", "type", "parent_id", "is_active", "is_saleable"]);
    }
  });

  return (
    <Dialog
      open
      onClose={onClose}
      title={isCreate ? "New location" : `Edit ${location.name}`}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" form="location-form" loading={isSubmitting}>{isCreate ? "Create" : "Save changes"}</Button>
        </>
      }
    >
      <form id="location-form" onSubmit={onSubmit} noValidate className="grid gap-4 sm:grid-cols-2">
        <Field label="Code" required hint="Unique within this warehouse, e.g. A-01-03." error={errors.code?.message}>
          {(props) => <Input {...props} className="font-mono uppercase" {...form.register("code")} />}
        </Field>
        <Field label="Name" required error={errors.name?.message}>
          {(props) => <Input {...props} {...form.register("name")} />}
        </Field>
        <Field label="Type" required error={errors.type?.message}>
          {(props) => (
            <Select {...props} {...form.register("type")}>
              {locationTypes.map((type) => <option key={type.value} value={type.value}>{type.label}</option>)}
            </Select>
          )}
        </Field>
        <Field label="Inside" error={errors.parent_id?.message}>
          {(props) => (
            <Select {...props} {...form.register("parent_id")}>
              <option value="">Top level</option>
              {parents.map(({ location: option, depth }) => (
                <option key={option.id} value={option.id}>{`${"\u00a0\u00a0".repeat(depth)}${option.code} — ${option.name}`}</option>
              ))}
            </Select>
          )}
        </Field>
        <label className="flex items-center gap-2 text-sm sm:col-span-2">
          <Checkbox {...form.register("is_active")} />
          Active (stock can be recorded here)
        </label>
        <label className="flex items-center gap-2 text-sm sm:col-span-2">
          <Checkbox {...form.register("is_saleable")} />
          Saleable (untick for quarantine, damaged or scrap holding areas. Stock here is never offered to sales orders. Only changeable while the location is empty.)
        </label>
      </form>
    </Dialog>
  );
}
