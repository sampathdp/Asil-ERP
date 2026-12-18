"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { AlertTriangle, CheckCircle2, Pencil, Plus, RotateCcw, Send, Trash2, Undo2, Upload } from "lucide-react";
import Link from "next/link";
import { useState } from "react";
import { Controller, useForm, useWatch } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { RequirePermission } from "@/components/layout/require-permission";
import { DetailList, orDash } from "@/components/master-data/detail-list";
import { type PickedProduct, ProductPicker } from "@/components/master-data/product-picker";
import { ReasonDialog } from "@/components/master-data/reason-dialog";
import { RecordHistory } from "@/components/master-data/record-history";
import { Button } from "@/components/ui/button";
import { ConfirmDialog, Dialog } from "@/components/ui/dialog";
import { Field, Input, Select } from "@/components/ui/form-controls";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { api, isApiError, newIdempotencyKey } from "@/lib/api/client";
import type { ApiItem, OpeningStockBatch, OpeningStockLine, OpeningStockReview } from "@/lib/api/types";
import { toastPostingError } from "@/components/inventory/posting-error";
import { useAuth } from "@/lib/auth/auth-context";
import { applyApiErrors, emptyToNull } from "@/lib/forms";
import { AMOUNT_PATTERN, formatMoney, formatQuantity } from "@/lib/money";
import { Permission } from "@/lib/permissions";
import { formatDate, formatDateTime } from "@/lib/utils";
import { flattenLocations, useWarehouseLocations } from "../../warehouses/[id]/warehouse-locations";
import { OpeningStockBatchDialog } from "../opening-stock-view";
import { OpeningStockStatusBadge } from "../opening-stock-status";

export function OpeningStockBatchView({ id }: { id: string }) {
  return (
    <RequirePermission anyOf={[Permission.WarehousesView]}>
      <OpeningStockBatchDetail id={id} />
    </RequirePermission>
  );
}

type OpenDialog =
  | { kind: "edit" }
  | { kind: "line"; line: OpeningStockLine | null }
  | { kind: "remove"; line: OpeningStockLine }
  | { kind: "submit" }
  | { kind: "reopen" }
  | { kind: "post" }
  | { kind: "reverse" }
  | null;

function OpeningStockBatchDetail({ id }: { id: string }) {
  const { can } = useAuth();
  const queryClient = useQueryClient();
  const [dialog, setDialog] = useState<OpenDialog>(null);
  const queryKey = ["opening-stock", "detail", id] as const;
  const batch = useQuery({
    queryKey,
    queryFn: () => api.get<ApiItem<OpeningStockBatch>>(`/opening-stock-batches/${id}`).then((r) => r.data),
  });

  const refresh = () => void queryClient.invalidateQueries({ queryKey: ["opening-stock"] });
  const [postingKey, setPostingKey] = useState(newIdempotencyKey);
  const action = useMutation({
    mutationFn: (
      request: { kind: "submit" } | { kind: "reopen"; reason: string } | { kind: "remove"; lineId: string } | { kind: "post" } | { kind: "reverse"; reason: string },
    ) => {
      if (request.kind === "remove") return api.delete<ApiItem<unknown>>(`/opening-stock-batches/${id}/lines/${request.lineId}`);
      if (request.kind === "reopen") return api.post<ApiItem<unknown>>(`/opening-stock-batches/${id}/reopen`, { reason: request.reason });
      if (request.kind === "post") return api.post<ApiItem<unknown>>(`/opening-stock-batches/${id}/post`, undefined, { idempotencyKey: postingKey });
      if (request.kind === "reverse") {
        return api.post<ApiItem<unknown>>(`/opening-stock-batches/${id}/reverse`, { reason: request.reason }, { idempotencyKey: postingKey });
      }
      return api.post<ApiItem<unknown>>(`/opening-stock-batches/${id}/submit`);
    },
    onSuccess: (response) => {
      toast.success(response.message ?? "Done.");
      setDialog(null);
      setPostingKey(newIdempotencyKey());
      refresh();
      void queryClient.invalidateQueries({ queryKey: ["inventory"] });
    },
    onError: (error) => {
      setPostingKey(newIdempotencyKey());
      toastPostingError(error);
    },
  });

  if (batch.isPending) return <Spinner label="Loading batch" />;
  if (batch.error) return <ErrorState error={batch.error} onRetry={() => batch.refetch()} />;
  const data = batch.data;
  const lines = data.lines ?? [];
  const editable = data.status === "draft" && can(Permission.OpeningStockPrepare);

  return (
    <>
      <PageHeader
        title={`Opening stock — ${data.warehouse?.name ?? ""}`}
        description={`Counted as of ${formatDate(data.as_of_date)}. Submitting sends the count for review; it does not post stock.`}
        actions={
          <div className="flex flex-wrap gap-2">
            {editable && (
              <>
                <Button variant="secondary" icon={<Pencil className="size-4" />} onClick={() => setDialog({ kind: "edit" })}>Edit</Button>
                <Button icon={<Send className="size-4" />} onClick={() => setDialog({ kind: "submit" })} disabled={lines.length === 0}>
                  Submit for review
                </Button>
              </>
            )}
            {data.status === "submitted" && can(Permission.OpeningStockPost) && (
              <Button icon={<Upload className="size-4" />} onClick={() => setDialog({ kind: "post" })}>Post to stock</Button>
            )}
            {data.status === "submitted" && can(Permission.OpeningStockReview) && (
              <Button variant="secondary" icon={<RotateCcw className="size-4" />} onClick={() => setDialog({ kind: "reopen" })}>Reopen</Button>
            )}
            {data.status === "posted" && can(Permission.InventoryReverse) && (
              <Button variant="danger" icon={<Undo2 className="size-4" />} onClick={() => setDialog({ kind: "reverse" })}>Reverse</Button>
            )}
          </div>
        }
      />
      <div className="grid gap-6 lg:grid-cols-3">
        <div className="space-y-6 lg:col-span-2">
          <Card>
            <CardHeader title="Batch" actions={<OpeningStockStatusBadge status={data.status} />} />
            <DetailList
              items={[
                { label: "Warehouse", value: data.warehouse ? `${data.warehouse.name} (${data.warehouse.code})` : "—" },
                { label: "Counted as of", value: formatDate(data.as_of_date) },
                { label: "Prepared by", value: data.prepared_by?.name ?? "—" },
                { label: "Submitted", value: data.submitted_by ? `${data.submitted_by.name}, ${formatDateTime(data.submitted_at)}` : "—" },
                ...(data.reference_number
                  ? [
                      {
                        label: "Posting",
                        value: can(Permission.InventoryViewLedger) ? (
                          <Link href={`/inventory/ledger?reference=${encodeURIComponent(data.reference_number)}`} className="font-mono text-primary hover:underline">
                            {data.reference_number}
                          </Link>
                        ) : (
                          <span className="font-mono">{data.reference_number}</span>
                        ),
                      },
                      { label: "Posted", value: data.posted_by ? `${data.posted_by.name}, ${formatDateTime(data.posted_at)}` : formatDateTime(data.posted_at) },
                    ]
                  : []),
                ...(data.reversed_at
                  ? [
                      { label: "Reversed", value: data.reversed_by ? `${data.reversed_by.name}, ${formatDateTime(data.reversed_at)}` : formatDateTime(data.reversed_at) },
                      { label: "Reversal reason", value: orDash(data.reversal_reason) },
                    ]
                  : []),
                { label: "Notes", value: orDash(data.notes) },
              ]}
            />
          </Card>
          {data.status === "submitted" && can(Permission.OpeningStockPost) && <PostingReviewCard batchId={id} />}
          <Card>
            <CardHeader
              title={`Lines (${lines.length})`}
              actions={editable && <Button size="sm" icon={<Plus className="size-4" />} onClick={() => setDialog({ kind: "line", line: null })}>Add line</Button>}
            />
            {lines.length === 0 ? (
              <p className="px-5 py-6 text-sm text-muted">No lines yet. Add each counted product, optionally with its location.</p>
            ) : (
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead className="bg-surface-muted text-left text-xs text-muted">
                    <tr>
                      <th className="px-5 py-2 font-medium">Product</th>
                      <th className="px-3 py-2 font-medium">Location</th>
                      <th className="px-3 py-2 text-right font-medium">Quantity</th>
                      <th className="px-3 py-2 text-right font-medium">Unit cost</th>
                      {editable && <th className="px-5 py-2"><span className="sr-only">Actions</span></th>}
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-border">
                    {lines.map((line) => (
                      <tr key={line.id}>
                        <td className="px-5 py-2">
                          <span className="font-mono text-sm font-medium">{line.product?.part_number}</span>
                          <p className="text-xs text-muted">{line.product?.description}</p>
                          {line.notes && <p className="text-xs text-ink-soft">{line.notes}</p>}
                        </td>
                        <td className="px-3 py-2">{line.location ? `${line.location.code} — ${line.location.name}` : <span className="text-muted">Whole warehouse</span>}</td>
                        <td className="px-3 py-2 text-right tabular-nums whitespace-nowrap">
                          {formatQuantity(line.quantity)} {line.product?.unit_code}
                        </td>
                        <td className="px-3 py-2 text-right tabular-nums">{formatMoney(line.unit_cost)}</td>
                        {editable && (
                          <td className="px-5 py-2 text-right whitespace-nowrap">
                            <Button variant="ghost" size="sm" icon={<Pencil className="size-4" />} onClick={() => setDialog({ kind: "line", line })} aria-label="Edit line" />
                            <Button variant="ghost" size="sm" icon={<Trash2 className="size-4" />} onClick={() => setDialog({ kind: "remove", line })} aria-label="Remove line" />
                          </td>
                        )}
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </Card>
        </div>
        <RecordHistory path={`/opening-stock-batches/${id}/history`} queryKey={queryKey} />
      </div>

      {dialog?.kind === "edit" && <OpeningStockBatchDialog batch={data} onClose={() => setDialog(null)} onSaved={refresh} />}
      {dialog?.kind === "line" && (
        <LineDialog batchId={id} warehouseId={data.warehouse?.id} line={dialog.line} onClose={() => setDialog(null)} onSaved={refresh} />
      )}
      <ConfirmDialog
        open={dialog?.kind === "remove"}
        title="Remove line?"
        message={dialog?.kind === "remove" ? `${dialog.line.product?.part_number ?? "This line"} will be removed from the batch.` : ""}
        confirmLabel="Remove"
        loading={action.isPending}
        onConfirm={() => dialog?.kind === "remove" && action.mutate({ kind: "remove", lineId: dialog.line.id })}
        onClose={() => setDialog(null)}
      />
      <ConfirmDialog
        open={dialog?.kind === "submit"}
        title="Submit for review?"
        message="The batch is locked until a reviewer reopens it. No stock is posted in this stage."
        confirmLabel="Submit"
        tone="primary"
        loading={action.isPending}
        onConfirm={() => action.mutate({ kind: "submit" })}
        onClose={() => setDialog(null)}
      />
      <ConfirmDialog
        open={dialog?.kind === "post"}
        title="Post opening stock?"
        message="Every line is posted to the stock ledger now, in one step, at its unit cost. A posted batch cannot be edited; mistakes are corrected by reversing the whole batch or with stock adjustments."
        confirmLabel="Post to stock"
        tone="primary"
        loading={action.isPending}
        onConfirm={() => action.mutate({ kind: "post" })}
        onClose={() => setDialog(null)}
      />
      {dialog?.kind === "reverse" && (
        <ReasonDialog
          title="Reverse opening stock"
          description="Removes the whole batch from stock with an opposite posting; the original stays in the ledger. Refused if any of that stock has already been used. A batch can be reversed only once."
          confirmLabel="Reverse"
          loading={action.isPending}
          onConfirm={(reason) => action.mutate({ kind: "reverse", reason })}
          onClose={() => setDialog(null)}
        />
      )}
      {dialog?.kind === "reopen" && (
        <ReasonDialog
          title="Reopen batch"
          description="The batch returns to draft so the preparer can correct it. The reason is recorded."
          confirmLabel="Reopen"
          tone="primary"
          loading={action.isPending}
          onConfirm={(reason) => action.mutate({ kind: "reopen", reason })}
          onClose={() => setDialog(null)}
        />
      )}
    </>
  );
}

const lineSchema = z.object({
  product: z.custom<PickedProduct | null>((value) => value !== null && value !== undefined, "Choose a product."),
  location_id: z.string(),
  quantity: z.string().trim().regex(AMOUNT_PATTERN, "A positive number, up to 4 decimals.").refine((value) => !/^0+(\.0+)?$/.test(value), "Must be more than zero."),
  unit_cost: z.union([z.literal(""), z.string().trim().regex(AMOUNT_PATTERN, "Up to 4 decimals.")]),
  notes: z.string().max(500),
});
type LineValues = z.infer<typeof lineSchema>;

function LineDialog({
  batchId,
  warehouseId,
  line,
  onClose,
  onSaved,
}: {
  batchId: string;
  warehouseId: string | undefined;
  line: OpeningStockLine | null;
  onClose: () => void;
  onSaved: () => void;
}) {
  const isCreate = line === null;
  const locations = useWarehouseLocations(warehouseId);
  const [idempotencyKey] = useState(newIdempotencyKey);
  const [productError, setProductError] = useState<string>();
  const form = useForm<LineValues>({
    resolver: zodResolver(lineSchema),
    defaultValues: {
      product: line?.product
        ? { id: line.product.id, part_number: line.product.part_number, description: line.product.description, unit_code: line.product.unit_code, allows_decimal: true }
        : null,
      location_id: line?.location?.id ?? "",
      quantity: line ? formatQuantity(line.quantity) : "",
      unit_cost: line?.unit_cost ? formatQuantity(line.unit_cost.amount) : "",
      notes: line?.notes ?? "",
    },
  });
  const { errors, isSubmitting } = form.formState;
  const product = useWatch({ control: form.control, name: "product" });
  const locationOptions = flattenLocations(locations.data ?? []).filter(
    ({ location }) => location.is_active || location.id === line?.location?.id,
  );

  const onSubmit = form.handleSubmit(async (values) => {
    const payload = {
      product_id: values.product?.id,
      location_id: emptyToNull(values.location_id),
      quantity: values.quantity,
      unit_cost: emptyToNull(values.unit_cost),
      notes: emptyToNull(values.notes),
    };
    setProductError(undefined);
    try {
      if (isCreate) {
        await api.post<ApiItem<OpeningStockLine>>(`/opening-stock-batches/${batchId}/lines`, payload, { idempotencyKey });
      } else {
        await api.put<ApiItem<OpeningStockLine>>(`/opening-stock-batches/${batchId}/lines/${line.id}`, payload);
      }
      toast.success(isCreate ? "Line added." : "Line updated.");
      onSaved();
      onClose();
    } catch (error) {
      applyApiErrors(error, form.setError, ["location_id", "quantity", "unit_cost", "notes"]);
      if (isApiError(error)) setProductError(error.fieldError("product_id"));
    }
  });

  return (
    <Dialog
      open
      onClose={onClose}
      size="lg"
      title={isCreate ? "Add line" : "Edit line"}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" form="line-form" loading={isSubmitting}>{isCreate ? "Add line" : "Save changes"}</Button>
        </>
      }
    >
      <form id="line-form" onSubmit={onSubmit} noValidate className="grid gap-4 sm:grid-cols-2">
        <div className="space-y-1.5 sm:col-span-2">
          <span className="block text-sm font-medium text-ink-soft">
            Product<span className="ml-0.5 text-danger" aria-hidden>*</span>
          </span>
          <Controller
            control={form.control}
            name="product"
            render={({ field }) => (
              <ProductPicker value={field.value} onChange={field.onChange} error={productError ?? errors.product?.message} />
            )}
          />
        </div>
        <Field label="Location" hint="Optional; leave empty to count against the whole warehouse." error={errors.location_id?.message}>
          {(props) => (
            <Select {...props} {...form.register("location_id")}>
              <option value="">Whole warehouse</option>
              {locationOptions.map(({ location, depth }) => (
                <option key={location.id} value={location.id}>{`${"\u00a0\u00a0".repeat(depth)}${location.code} — ${location.name}`}</option>
              ))}
            </Select>
          )}
        </Field>
        <Field
          label={`Quantity${product?.unit_code ? ` (${product.unit_code})` : ""}`}
          required
          hint={product && !product.allows_decimal && isCreate ? "Whole numbers only for this unit." : undefined}
          error={errors.quantity?.message}
        >
          {(props) => <Input {...props} inputMode="decimal" {...form.register("quantity")} />}
        </Field>
        <Field label="Unit cost (LKR)" hint="Required before the batch can be posted; it starts the product's average cost." error={errors.unit_cost?.message}>
          {(props) => <Input {...props} inputMode="decimal" placeholder="0.00" {...form.register("unit_cost")} />}
        </Field>
        <Field label="Notes" error={errors.notes?.message}>
          {(props) => <Input {...props} {...form.register("notes")} />}
        </Field>
      </form>
    </Dialog>
  );
}

/** Pre-posting check: totals and every problem that would stop posting. */
function PostingReviewCard({ batchId }: { batchId: string }) {
  const { can } = useAuth();
  const review = useQuery({
    queryKey: ["opening-stock", "detail", batchId, "posting-review"],
    queryFn: () => api.get<ApiItem<OpeningStockReview>>(`/opening-stock-batches/${batchId}/posting-review`).then((response) => response.data),
  });

  return (
    <Card>
      <CardHeader title="Posting review" description="Checked again, under lock, when the batch is posted." />
      {review.isPending ? (
        <Spinner label="Checking batch" />
      ) : review.error ? (
        <ErrorState error={review.error} onRetry={() => review.refetch()} />
      ) : (
        <div className="space-y-3 p-5 text-sm">
          <p className="flex items-center gap-2">
            {review.data.can_post ? (
              <>
                <CheckCircle2 className="size-4 text-success" aria-hidden />
                Ready to post {review.data.line_count} line{review.data.line_count === 1 ? "" : "s"}
                {can(Permission.InventoryViewCosts) && review.data.total_value ? `, total value ${formatMoney(review.data.total_value)}` : ""}.
              </>
            ) : (
              <>
                <AlertTriangle className="size-4 text-warning" aria-hidden />
                Fix these before posting:
              </>
            )}
          </p>
          {review.data.issues.length > 0 && (
            <ul className="list-disc space-y-1 pl-6 text-ink-soft">
              {review.data.issues.map((issue, index) => (
                <li key={`${issue.code}-${issue.line_id ?? "batch"}-${index}`}>{issue.message}</li>
              ))}
            </ul>
          )}
        </div>
      )}
    </Card>
  );
}
