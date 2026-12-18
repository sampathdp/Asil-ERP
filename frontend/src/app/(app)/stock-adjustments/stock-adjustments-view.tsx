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
import { AdjustmentStatusBadge } from "@/components/inventory/inventory-badges";
import { DateRangeFilter, FilterBar, WarehouseFilter, useInventoryWarehouses } from "@/components/inventory/inventory-filters";
import { RequirePermission } from "@/components/layout/require-permission";
import { DataTable, SearchInput, TablePagination, type Column } from "@/components/tables/data-table";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Field, Input, Select, Textarea } from "@/components/ui/form-controls";
import { Card, PageHeader } from "@/components/ui/surface";
import { api, newIdempotencyKey } from "@/lib/api/client";
import type { AdjustmentReason, ApiItem, ApiList, StockAdjustment } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { applyApiErrors, emptyToNull } from "@/lib/forms";
import { toQuery, useListState } from "@/lib/hooks/use-list-state";
import { adjustmentReasonLabels, adjustmentStatusLabels, todayInColombo } from "@/lib/inventory";
import { Permission } from "@/lib/permissions";
import { formatDate, formatDateTime } from "@/lib/utils";

export function StockAdjustmentsView() {
  const { can } = useAuth();
  const list = useListState({ sort: "-created_at" });
  const [creating, setCreating] = useState(false);
  const adjustments = useQuery({
    queryKey: ["stock-adjustments", "list", list.params],
    queryFn: () => api.get<ApiList<StockAdjustment>>("/stock-adjustments", { query: toQuery(list.params) }),
    placeholderData: (previous) => previous,
  });

  const columns: Column<StockAdjustment>[] = [
    {
      key: "number",
      header: "Number",
      sortKey: "number",
      cell: (row) => (
        <Link href={`/stock-adjustments/${row.id}`} className="font-mono font-medium text-ink hover:text-primary hover:underline">
          {row.number}
        </Link>
      ),
    },
    { key: "warehouse", header: "Warehouse", cell: (row) => (row.warehouse ? `${row.warehouse.name} (${row.warehouse.code})` : "—") },
    { key: "date", header: "Date", sortKey: "transaction_date", cell: (row) => <span className="whitespace-nowrap">{formatDate(row.transaction_date)}</span> },
    { key: "reason", header: "Reason", cell: (row) => row.reason_label },
    { key: "lines", header: "Lines", className: "text-right", cell: (row) => <span className="tabular-nums">{row.line_count ?? 0}</span> },
    { key: "created", header: "Created", sortKey: "created_at", cell: (row) => <span className="whitespace-nowrap">{formatDateTime(row.created_at)}</span> },
    { key: "status", header: "Status", cell: (row) => <AdjustmentStatusBadge status={row.status} /> },
  ];

  return (
    <RequirePermission anyOf={[Permission.StockAdjustmentsView]}>
      <PageHeader
        title="Stock adjustments"
        description="Corrections to stock on hand. Nothing changes until someone other than the preparer approves the adjustment."
        actions={can(Permission.StockAdjustmentsCreate) && <Button icon={<Plus className="size-4" />} onClick={() => setCreating(true)}>New adjustment</Button>}
      />
      <Card>
        <FilterBar>
          <SearchInput value={list.search} onChange={list.setSearch} placeholder="Search number…" />
          <WarehouseFilter value={list.filter.warehouse_id} onChange={(value) => list.setFilter("warehouse_id", value)} />
          <Select aria-label="Filter by status" className="w-full sm:w-48" value={list.filter.status ?? ""} onChange={(event) => list.setFilter("status", event.target.value)}>
            <option value="">All statuses</option>
            {Object.entries(adjustmentStatusLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
          </Select>
          <Select aria-label="Filter by reason" className="w-full sm:w-48" value={list.filter.reason ?? ""} onChange={(event) => list.setFilter("reason", event.target.value)}>
            <option value="">All reasons</option>
            {Object.entries(adjustmentReasonLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
          </Select>
          <DateRangeFilter
            from={list.filter.date_from}
            to={list.filter.date_to}
            onFromChange={(value) => list.setFilter("date_from", value)}
            onToChange={(value) => list.setFilter("date_to", value)}
          />
        </FilterBar>
        <DataTable
          columns={columns}
          rows={adjustments.data?.data}
          rowKey={(row) => row.id}
          isLoading={adjustments.isPending}
          error={adjustments.error}
          onRetry={() => adjustments.refetch()}
          sort={list.sort}
          onSortChange={list.setSort}
          emptyTitle="No stock adjustments"
        />
        <TablePagination pagination={adjustments.data?.meta?.pagination} onPageChange={list.setPage} />
      </Card>
      {creating && <AdjustmentDialog adjustment={null} onClose={() => setCreating(false)} />}
    </RequirePermission>
  );
}

const reasons = Object.keys(adjustmentReasonLabels) as [AdjustmentReason, ...AdjustmentReason[]];

const schema = z
  .object({
    warehouse_id: z.string(),
    transaction_date: z.string().regex(/^\d{4}-\d{2}-\d{2}$/, "Choose a date."),
    reason: z.enum(reasons, { message: "Choose a reason." }),
    notes: z.string().max(1000),
  })
  .refine((values) => values.reason !== "other" || values.notes.trim() !== "", {
    message: 'Explain the adjustment when the reason is "Other".',
    path: ["notes"],
  });
type Values = z.infer<typeof schema>;

/** Start an adjustment (warehouse, date, reason) or edit a draft's header. */
export function AdjustmentDialog({ adjustment, onClose, onSaved }: { adjustment: StockAdjustment | null; onClose: () => void; onSaved?: () => void }) {
  const isCreate = adjustment === null;
  const router = useRouter();
  const warehouses = useInventoryWarehouses();
  const [idempotencyKey] = useState(newIdempotencyKey);
  const form = useForm<Values>({
    resolver: zodResolver(isCreate ? schema.refine((values) => values.warehouse_id !== "", { message: "Choose a warehouse.", path: ["warehouse_id"] }) : schema),
    defaultValues: {
      warehouse_id: adjustment?.warehouse?.id ?? "",
      transaction_date: adjustment?.transaction_date ?? todayInColombo(),
      reason: adjustment?.reason ?? "count_variance",
      notes: adjustment?.notes ?? "",
    },
  });
  const { errors, isSubmitting } = form.formState;

  const onSubmit = form.handleSubmit(async (values) => {
    const body = { transaction_date: values.transaction_date, reason: values.reason, notes: emptyToNull(values.notes) };
    try {
      const response = isCreate
        ? await api.post<ApiItem<StockAdjustment>>("/stock-adjustments", { ...body, warehouse_id: values.warehouse_id }, { idempotencyKey })
        : await api.put<ApiItem<StockAdjustment>>(`/stock-adjustments/${adjustment.id}`, body);
      toast.success(response.message ?? "Saved.");
      onSaved?.();
      onClose();
      if (isCreate) router.push(`/stock-adjustments/${response.data.id}`);
    } catch (error) {
      applyApiErrors(error, form.setError, ["warehouse_id", "transaction_date", "reason", "notes"]);
    }
  });

  return (
    <Dialog
      open
      onClose={onClose}
      title={isCreate ? "New stock adjustment" : "Edit adjustment"}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" form="adjustment-form" loading={isSubmitting}>{isCreate ? "Start adjustment" : "Save changes"}</Button>
        </>
      }
    >
      <form id="adjustment-form" onSubmit={onSubmit} noValidate className="grid gap-4">
        {isCreate && (
          <Field label="Warehouse" required error={errors.warehouse_id?.message}>
            {(props) => (
              <Select {...props} {...form.register("warehouse_id")}>
                <option value="">Choose…</option>
                {warehouses.data?.map((warehouse) => <option key={warehouse.id} value={warehouse.id}>{warehouse.name} ({warehouse.code})</option>)}
              </Select>
            )}
          </Field>
        )}
        <Field label="Transaction date" required hint="Today or earlier. Costing follows the order of posting." error={errors.transaction_date?.message}>
          {(props) => <Input {...props} type="date" max={todayInColombo()} {...form.register("transaction_date")} />}
        </Field>
        <Field label="Reason" required error={errors.reason?.message}>
          {(props) => (
            <Select {...props} {...form.register("reason")}>
              {Object.entries(adjustmentReasonLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
            </Select>
          )}
        </Field>
        <Field label="Notes" error={errors.notes?.message}>
          {(props) => <Textarea {...props} rows={3} {...form.register("notes")} />}
        </Field>
      </form>
    </Dialog>
  );
}
