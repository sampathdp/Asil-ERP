"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useQuery } from "@tanstack/react-query";
import { ArrowRight, Plus } from "lucide-react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { useState } from "react";
import { useForm } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { TransferStatusBadge } from "@/components/inventory/inventory-badges";
import { DateRangeFilter, FilterBar, WarehouseFilter, useAllWarehouses, useInventoryWarehouses } from "@/components/inventory/inventory-filters";
import { RequirePermission } from "@/components/layout/require-permission";
import { DataTable, SearchInput, TablePagination, type Column } from "@/components/tables/data-table";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Field, Input, Select, Textarea } from "@/components/ui/form-controls";
import { Card, PageHeader } from "@/components/ui/surface";
import { api, newIdempotencyKey } from "@/lib/api/client";
import type { ApiItem, ApiList, StockTransfer } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { applyApiErrors, emptyToNull } from "@/lib/forms";
import { toQuery, useListState } from "@/lib/hooks/use-list-state";
import { todayInColombo, transferStatusLabels } from "@/lib/inventory";
import { Permission } from "@/lib/permissions";
import { formatDate, formatDateTime } from "@/lib/utils";

export function StockTransfersView() {
  const { can } = useAuth();
  const list = useListState({ sort: "-created_at" });
  const [creating, setCreating] = useState(false);
  const transfers = useQuery({
    queryKey: ["stock-transfers", "list", list.params],
    queryFn: () => api.get<ApiList<StockTransfer>>("/stock-transfers", { query: toQuery(list.params) }),
    placeholderData: (previous) => previous,
  });

  const columns: Column<StockTransfer>[] = [
    {
      key: "number",
      header: "Number",
      sortKey: "number",
      cell: (row) => (
        <Link href={`/stock-transfers/${row.id}`} className="font-mono font-medium text-ink hover:text-primary hover:underline">
          {row.number}
        </Link>
      ),
    },
    {
      key: "route",
      header: "From → to",
      cell: (row) => (
        <span className="inline-flex items-center gap-1.5 whitespace-nowrap">
          {row.source_warehouse?.code}
          <ArrowRight className="size-3.5 text-muted" aria-label="to" />
          {row.destination_warehouse?.code}
        </span>
      ),
    },
    { key: "date", header: "Date", sortKey: "transaction_date", cell: (row) => <span className="whitespace-nowrap">{formatDate(row.transaction_date)}</span> },
    { key: "lines", header: "Lines", className: "text-right", cell: (row) => <span className="tabular-nums">{row.line_count ?? 0}</span> },
    { key: "created", header: "Created", sortKey: "created_at", cell: (row) => <span className="whitespace-nowrap">{formatDateTime(row.created_at)}</span> },
    { key: "status", header: "Status", cell: (row) => <TransferStatusBadge status={row.status} /> },
  ];

  return (
    <RequirePermission anyOf={[Permission.StockTransfersView]}>
      <PageHeader
        title="Warehouse transfers"
        description="Stock moved between warehouses or locations: approved, dispatched in full, then received (in one or more receipts)."
        actions={can(Permission.StockTransfersCreate) && <Button icon={<Plus className="size-4" />} onClick={() => setCreating(true)}>New transfer</Button>}
      />
      <Card>
        <FilterBar>
          <SearchInput value={list.search} onChange={list.setSearch} placeholder="Search number…" />
          <WarehouseFilter value={list.filter.warehouse_id} onChange={(value) => list.setFilter("warehouse_id", value)} label="Filter by warehouse (either side)" />
          <Select aria-label="Filter by status" className="w-full sm:w-48" value={list.filter.status ?? ""} onChange={(event) => list.setFilter("status", event.target.value)}>
            <option value="">All statuses</option>
            {Object.entries(transferStatusLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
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
          rows={transfers.data?.data}
          rowKey={(row) => row.id}
          isLoading={transfers.isPending}
          error={transfers.error}
          onRetry={() => transfers.refetch()}
          sort={list.sort}
          onSortChange={list.setSort}
          emptyTitle="No transfers"
        />
        <TablePagination pagination={transfers.data?.meta?.pagination} onPageChange={list.setPage} />
      </Card>
      {creating && <TransferDialog transfer={null} onClose={() => setCreating(false)} />}
    </RequirePermission>
  );
}

const schema = z.object({
  source_warehouse_id: z.string(),
  destination_warehouse_id: z.string(),
  transaction_date: z.string().regex(/^\d{4}-\d{2}-\d{2}$/, "Choose a date."),
  notes: z.string().max(1000),
});
type Values = z.infer<typeof schema>;

/** Start a transfer (source, destination, date) or edit a draft's date and notes. */
export function TransferDialog({ transfer, onClose, onSaved }: { transfer: StockTransfer | null; onClose: () => void; onSaved?: () => void }) {
  const isCreate = transfer === null;
  const router = useRouter();
  const sources = useInventoryWarehouses();
  const destinations = useAllWarehouses();
  const [idempotencyKey] = useState(newIdempotencyKey);
  const form = useForm<Values>({
    resolver: zodResolver(
      isCreate
        ? schema
            .refine((values) => values.source_warehouse_id !== "", { message: "Choose the source warehouse.", path: ["source_warehouse_id"] })
            .refine((values) => values.destination_warehouse_id !== "", { message: "Choose the destination warehouse.", path: ["destination_warehouse_id"] })
        : schema,
    ),
    defaultValues: {
      source_warehouse_id: transfer?.source_warehouse?.id ?? "",
      destination_warehouse_id: transfer?.destination_warehouse?.id ?? "",
      transaction_date: transfer?.transaction_date ?? todayInColombo(),
      notes: transfer?.notes ?? "",
    },
  });
  const { errors, isSubmitting } = form.formState;

  const onSubmit = form.handleSubmit(async (values) => {
    const body = { transaction_date: values.transaction_date, notes: emptyToNull(values.notes) };
    try {
      const response = isCreate
        ? await api.post<ApiItem<StockTransfer>>(
            "/stock-transfers",
            { ...body, source_warehouse_id: values.source_warehouse_id, destination_warehouse_id: values.destination_warehouse_id },
            { idempotencyKey },
          )
        : await api.put<ApiItem<StockTransfer>>(`/stock-transfers/${transfer.id}`, body);
      toast.success(response.message ?? "Saved.");
      onSaved?.();
      onClose();
      if (isCreate) router.push(`/stock-transfers/${response.data.id}`);
    } catch (error) {
      applyApiErrors(error, form.setError, ["source_warehouse_id", "destination_warehouse_id", "transaction_date", "notes"]);
    }
  });

  return (
    <Dialog
      open
      onClose={onClose}
      title={isCreate ? "New warehouse transfer" : "Edit transfer"}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" form="transfer-form" loading={isSubmitting}>{isCreate ? "Start transfer" : "Save changes"}</Button>
        </>
      }
    >
      <form id="transfer-form" onSubmit={onSubmit} noValidate className="grid gap-4">
        {isCreate && (
          <>
            <Field label="From warehouse" required error={errors.source_warehouse_id?.message}>
              {(props) => (
                <Select {...props} {...form.register("source_warehouse_id")}>
                  <option value="">Choose…</option>
                  {sources.data?.map((warehouse) => <option key={warehouse.id} value={warehouse.id}>{warehouse.name} ({warehouse.code})</option>)}
                </Select>
              )}
            </Field>
            <Field
              label="To warehouse"
              required
              hint="Choose the same warehouse to move stock between its locations."
              error={errors.destination_warehouse_id?.message}
            >
              {(props) => (
                <Select {...props} {...form.register("destination_warehouse_id")}>
                  <option value="">Choose…</option>
                  {destinations.data
                    ?.filter((warehouse) => warehouse.is_active !== false)
                    .map((warehouse) => <option key={warehouse.id} value={warehouse.id}>{warehouse.name} ({warehouse.code})</option>)}
                </Select>
              )}
            </Field>
          </>
        )}
        <Field label="Transfer date" required error={errors.transaction_date?.message}>
          {(props) => <Input {...props} type="date" max={todayInColombo()} {...form.register("transaction_date")} />}
        </Field>
        <Field label="Notes" error={errors.notes?.message}>
          {(props) => <Textarea {...props} rows={3} {...form.register("notes")} />}
        </Field>
      </form>
    </Dialog>
  );
}
