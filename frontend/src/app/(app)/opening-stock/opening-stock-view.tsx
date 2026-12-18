"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useQuery } from "@tanstack/react-query";
import { Plus } from "lucide-react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { useState } from "react";
import { useForm } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { RequirePermission } from "@/components/layout/require-permission";
import { DataTable, TablePagination, type Column } from "@/components/tables/data-table";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Field, Input, Select, Textarea } from "@/components/ui/form-controls";
import { Card, PageHeader } from "@/components/ui/surface";
import { api, newIdempotencyKey } from "@/lib/api/client";
import type { ApiItem, ApiList, OpeningStockBatch } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { applyApiErrors, emptyToNull } from "@/lib/forms";
import { toQuery, useListState } from "@/lib/hooks/use-list-state";
import { useWarehouseOptions } from "@/lib/hooks/use-options";
import { Permission } from "@/lib/permissions";
import { formatDate, formatDateTime } from "@/lib/utils";
import { OpeningStockStatusBadge } from "./opening-stock-status";

export function OpeningStockView({ initialWarehouseId }: { initialWarehouseId?: string }) {
  const { can } = useAuth();
  const list = useListState({ sort: "-created_at", filter: initialWarehouseId ? { warehouse_id: initialWarehouseId } : {} });
  const [creating, setCreating] = useState(false);
  const warehouses = useWarehouseOptions();

  const batches = useQuery({
    queryKey: ["opening-stock", "list", list.params],
    queryFn: () => api.get<ApiList<OpeningStockBatch>>("/opening-stock-batches", { query: toQuery(list.params) }),
    placeholderData: (previous) => previous,
  });

  const columns: Column<OpeningStockBatch>[] = [
    {
      key: "warehouse",
      header: "Warehouse",
      cell: (b) => (
        <Link href={`/opening-stock/${b.id}`} className="font-medium text-ink hover:text-primary hover:underline">
          {b.warehouse ? `${b.warehouse.name} (${b.warehouse.code})` : "—"}
        </Link>
      ),
    },
    { key: "as_of", header: "As of", sortKey: "as_of_date", cell: (b) => formatDate(b.as_of_date) },
    { key: "lines", header: "Lines", className: "text-right", cell: (b) => <span className="tabular-nums">{b.line_count ?? 0}</span> },
    { key: "prepared", header: "Prepared by", cell: (b) => b.prepared_by?.name ?? "—" },
    { key: "created", header: "Started", sortKey: "created_at", cell: (b) => formatDateTime(b.created_at) },
    { key: "status", header: "Status", cell: (b) => <OpeningStockStatusBadge status={b.status} /> },
  ];

  return (
    <RequirePermission anyOf={[Permission.WarehousesView]}>
      <PageHeader
        title="Opening stock"
        description="Count sheets for the quantities on hand when the system goes live. Stock moves only when a reviewed batch is posted."
        actions={can(Permission.OpeningStockPrepare) && <Button icon={<Plus className="size-4" />} onClick={() => setCreating(true)}>New batch</Button>}
      />
      <Card>
        <div className="flex flex-wrap items-center gap-3 border-b border-border p-4">
          <Select aria-label="Filter by warehouse" className="w-60" value={list.filter.warehouse_id ?? ""} onChange={(event) => list.setFilter("warehouse_id", event.target.value)}>
            <option value="">All warehouses</option>
            {warehouses.data?.map((warehouse) => <option key={warehouse.id} value={warehouse.id}>{warehouse.name}</option>)}
          </Select>
          <Select aria-label="Filter by status" className="w-48" value={list.filter.status ?? ""} onChange={(event) => list.setFilter("status", event.target.value)}>
            <option value="">All statuses</option>
            <option value="draft">Draft</option>
            <option value="submitted">Submitted for review</option>
            <option value="posted">Posted</option>
            <option value="reversed">Reversed</option>
          </Select>
        </div>
        <DataTable
          columns={columns}
          rows={batches.data?.data}
          rowKey={(b) => b.id}
          isLoading={batches.isPending}
          error={batches.error}
          onRetry={() => batches.refetch()}
          sort={list.sort}
          onSortChange={list.setSort}
          emptyTitle="No opening stock batches"
        />
        <TablePagination pagination={batches.data?.meta?.pagination} onPageChange={list.setPage} />
      </Card>
      {creating && <OpeningStockBatchDialog batch={null} onClose={() => setCreating(false)} />}
    </RequirePermission>
  );
}

const schema = z.object({
  warehouse_id: z.string(),
  as_of_date: z.string().regex(/^\d{4}-\d{2}-\d{2}$/, "Choose a date."),
  notes: z.string().max(1000),
});
type Values = z.infer<typeof schema>;

/** Start a batch (warehouse + count date) or edit a draft's date and notes. */
export function OpeningStockBatchDialog({ batch, onClose, onSaved }: { batch: OpeningStockBatch | null; onClose: () => void; onSaved?: () => void }) {
  const isCreate = batch === null;
  const router = useRouter();
  const warehouses = useWarehouseOptions();
  const [idempotencyKey] = useState(newIdempotencyKey);
  const form = useForm<Values>({
    resolver: zodResolver(
      isCreate ? schema.refine((values) => values.warehouse_id !== "", { message: "Choose a warehouse.", path: ["warehouse_id"] }) : schema,
    ),
    defaultValues: { warehouse_id: batch?.warehouse?.id ?? "", as_of_date: batch?.as_of_date ?? "", notes: batch?.notes ?? "" },
  });
  const { errors, isSubmitting } = form.formState;

  const onSubmit = form.handleSubmit(async (values) => {
    try {
      const response = isCreate
        ? await api.post<ApiItem<OpeningStockBatch>>(
            "/opening-stock-batches",
            { warehouse_id: values.warehouse_id, as_of_date: values.as_of_date, notes: emptyToNull(values.notes) },
            { idempotencyKey },
          )
        : await api.put<ApiItem<OpeningStockBatch>>(`/opening-stock-batches/${batch.id}`, {
            as_of_date: values.as_of_date,
            notes: emptyToNull(values.notes),
          });
      toast.success(response.message ?? "Saved.");
      onSaved?.();
      onClose();
      if (isCreate) router.push(`/opening-stock/${response.data.id}`);
    } catch (error) {
      applyApiErrors(error, form.setError, ["warehouse_id", "as_of_date", "notes"]);
    }
  });

  return (
    <Dialog
      open
      onClose={onClose}
      title={isCreate ? "New opening stock batch" : "Edit batch"}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" form="batch-form" loading={isSubmitting}>{isCreate ? "Start batch" : "Save changes"}</Button>
        </>
      }
    >
      <form id="batch-form" onSubmit={onSubmit} noValidate className="grid gap-4">
        {isCreate && (
          <Field label="Warehouse" required error={errors.warehouse_id?.message}>
            {(props) => (
              <Select {...props} {...form.register("warehouse_id")}>
                <option value="">Choose…</option>
                {warehouses.data?.filter((warehouse) => warehouse.is_active).map((warehouse) => (
                  <option key={warehouse.id} value={warehouse.id}>{warehouse.name} ({warehouse.code})</option>
                ))}
              </Select>
            )}
          </Field>
        )}
        <Field label="Counted as of" required hint="The date the quantities were counted." error={errors.as_of_date?.message}>
          {(props) => <Input {...props} type="date" {...form.register("as_of_date")} />}
        </Field>
        <Field label="Notes" error={errors.notes?.message}>
          {(props) => <Textarea {...props} rows={3} {...form.register("notes")} />}
        </Field>
      </form>
    </Dialog>
  );
}
