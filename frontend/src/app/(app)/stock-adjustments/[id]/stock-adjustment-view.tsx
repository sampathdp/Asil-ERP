"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Ban, CheckCircle2, Pencil, Plus, Send, Trash2, Undo2, XCircle } from "lucide-react";
import Link from "next/link";
import { useState } from "react";
import { Controller, useForm, useWatch } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { AdjustmentStatusBadge } from "@/components/inventory/inventory-badges";
import { toastPostingError } from "@/components/inventory/posting-error";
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
import type { ApiItem, StockAdjustment, StockAdjustmentLine } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { applyApiErrors, emptyToNull, errorMessage } from "@/lib/forms";
import { quantityError } from "@/lib/inventory";
import { AMOUNT_PATTERN, formatMoney, formatQuantity } from "@/lib/money";
import { Permission } from "@/lib/permissions";
import { formatDate, formatDateTime } from "@/lib/utils";
import { flattenLocations, useWarehouseLocations } from "../../warehouses/[id]/warehouse-locations";
import { AdjustmentDialog } from "../stock-adjustments-view";

export function StockAdjustmentView({ id }: { id: string }) {
  return (
    <RequirePermission anyOf={[Permission.StockAdjustmentsView]}>
      <AdjustmentDetail id={id} />
    </RequirePermission>
  );
}

type Action = "submit" | "approve" | "reject" | "cancel" | "reverse";
type OpenDialog =
  | { kind: "edit" }
  | { kind: "line"; line: StockAdjustmentLine | null }
  | { kind: "remove"; line: StockAdjustmentLine }
  | { kind: Action }
  | null;

function AdjustmentDetail({ id }: { id: string }) {
  const { can, user } = useAuth();
  const queryClient = useQueryClient();
  const [dialog, setDialog] = useState<OpenDialog>(null);
  const [idempotencyKey, setIdempotencyKey] = useState(newIdempotencyKey);
  const queryKey = ["stock-adjustments", "detail", id] as const;
  const adjustment = useQuery({
    queryKey,
    queryFn: () => api.get<ApiItem<StockAdjustment>>(`/stock-adjustments/${id}`).then((response) => response.data),
  });

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ["stock-adjustments"] });
    void queryClient.invalidateQueries({ queryKey: ["inventory"] });
  };

  const action = useMutation({
    mutationFn: (request: { kind: Action; reason?: string } | { kind: "remove"; lineId: string }) => {
      if (request.kind === "remove") return api.delete<ApiItem<unknown>>(`/stock-adjustments/${id}/lines/${request.lineId}`);
      const posting = request.kind === "approve" || request.kind === "reverse";
      return api.post<ApiItem<unknown>>(
        `/stock-adjustments/${id}/${request.kind}`,
        request.reason === undefined ? undefined : { reason: request.reason },
        posting ? { idempotencyKey } : undefined,
      );
    },
    onSuccess: (response) => {
      toast.success(response.message ?? "Done.");
      setDialog(null);
      setIdempotencyKey(newIdempotencyKey());
      refresh();
    },
    onError: (error) => {
      // A refused posting changed nothing; a retry is a new request.
      setIdempotencyKey(newIdempotencyKey());
      toastPostingError(error);
    },
  });

  if (adjustment.isPending) return <Spinner label="Loading adjustment" />;
  if (adjustment.error) return <ErrorState error={adjustment.error} onRetry={() => adjustment.refetch()} />;
  const data = adjustment.data;
  const lines = data.lines ?? [];
  const editable = (data.status === "draft" || data.status === "rejected") && can(Permission.StockAdjustmentsCreate);
  const cancellable = ["draft", "submitted", "rejected"].includes(data.status) && can(Permission.StockAdjustmentsCreate);
  const isCreator = data.created_by?.id === user?.id;
  const approvable = data.status === "submitted" && can(Permission.StockAdjustmentsApprove);
  const reversible = data.status === "posted" && can(Permission.InventoryReverse);
  const showCosts = can(Permission.InventoryViewCosts);
  const ledger = can(Permission.InventoryViewLedger);

  return (
    <>
      <PageHeader
        title={`Stock adjustment ${data.number}`}
        description={`${data.warehouse ? `${data.warehouse.name} · ` : ""}${formatDate(data.transaction_date)} · ${data.reason_label}`}
        actions={
          <div className="flex flex-wrap gap-2">
            {editable && (
              <>
                <Button variant="secondary" icon={<Pencil className="size-4" />} onClick={() => setDialog({ kind: "edit" })}>Edit</Button>
                <Button icon={<Send className="size-4" />} onClick={() => setDialog({ kind: "submit" })} disabled={lines.length === 0}>
                  Submit for approval
                </Button>
              </>
            )}
            {approvable && (
              <>
                <Button
                  icon={<CheckCircle2 className="size-4" />}
                  onClick={() => setDialog({ kind: "approve" })}
                  disabled={isCreator}
                  title={isCreator ? "Someone other than the creator must approve." : undefined}
                >
                  Approve & post
                </Button>
                <Button variant="secondary" icon={<XCircle className="size-4" />} onClick={() => setDialog({ kind: "reject" })}>Reject</Button>
              </>
            )}
            {cancellable && (
              <Button variant="ghost" icon={<Ban className="size-4" />} onClick={() => setDialog({ kind: "cancel" })}>Cancel adjustment</Button>
            )}
            {reversible && (
              <Button variant="danger" icon={<Undo2 className="size-4" />} onClick={() => setDialog({ kind: "reverse" })}>Reverse</Button>
            )}
          </div>
        }
      />
      {approvable && isCreator && (
        <p className="mb-4 rounded-lg border border-warning/30 bg-warning-soft px-4 py-3 text-sm text-warning">
          You created this adjustment, so another approver must approve it.
        </p>
      )}
      <div className="grid gap-6 lg:grid-cols-3">
        <div className="space-y-6 lg:col-span-2">
          <Card>
            <CardHeader title="Adjustment" actions={<AdjustmentStatusBadge status={data.status} />} />
            <DetailList
              items={[
                { label: "Warehouse", value: data.warehouse ? `${data.warehouse.name} (${data.warehouse.code})` : "—" },
                { label: "Transaction date", value: formatDate(data.transaction_date) },
                { label: "Reason", value: data.reason_label },
                { label: "Created by", value: data.created_by?.name ?? "—" },
                { label: "Submitted", value: data.submitted_by ? `${data.submitted_by.name}, ${formatDateTime(data.submitted_at)}` : "—" },
                { label: "Approved", value: data.approved_by ? `${data.approved_by.name}, ${formatDateTime(data.approved_at)}` : "—" },
                ...(data.rejected_by ? [{ label: "Rejected", value: `${data.rejected_by.name}, ${formatDateTime(data.rejected_at)}` }] : []),
                ...(data.reversed_by ? [{ label: "Reversed", value: `${data.reversed_by.name}, ${formatDateTime(data.reversed_at)}` }] : []),
                ...(data.status_reason ? [{ label: "Status reason", value: data.status_reason }] : []),
                ...(data.posting
                  ? [{ label: "Posting", value: ledger ? <Link href={`/inventory/postings/${data.posting.id}`} className="font-mono text-primary hover:underline">{data.posting.reference_number}</Link> : data.posting.reference_number }]
                  : []),
                ...(data.reversal_posting
                  ? [{ label: "Reversal", value: ledger ? <Link href={`/inventory/postings/${data.reversal_posting.id}`} className="font-mono text-primary hover:underline">{data.reversal_posting.reference_number}</Link> : data.reversal_posting.reference_number }]
                  : []),
                { label: "Notes", value: orDash(data.notes) },
              ]}
            />
          </Card>
          <Card>
            <CardHeader
              title={`Lines (${lines.length})`}
              description="Increases are valued at the current average cost; decreases leave at the average cost."
              actions={editable && <Button size="sm" icon={<Plus className="size-4" />} onClick={() => setDialog({ kind: "line", line: null })}>Add line</Button>}
            />
            {lines.length === 0 ? (
              <p className="px-5 py-6 text-sm text-muted">No lines yet. Add each product whose quantity changes.</p>
            ) : (
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead className="bg-surface-muted text-left text-xs text-muted">
                    <tr>
                      <th className="px-5 py-2 font-medium">Product</th>
                      <th className="px-3 py-2 font-medium">Location</th>
                      <th className="px-3 py-2 font-medium">Change</th>
                      <th className="px-3 py-2 text-right font-medium">Quantity</th>
                      {showCosts && <th className="px-3 py-2 text-right font-medium">Unit cost (new stock)</th>}
                      {editable && <th className="px-5 py-2"><span className="sr-only">Actions</span></th>}
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-border">
                    {lines.map((line) => (
                      <tr key={line.id}>
                        <td className="px-5 py-2">
                          <span className="font-mono font-medium">{line.product?.part_number}</span>
                          <p className="text-xs text-muted">{line.product?.description}</p>
                          {line.notes && <p className="text-xs text-ink-soft">{line.notes}</p>}
                        </td>
                        <td className="px-3 py-2">{line.location ? `${line.location.code} — ${line.location.name}` : <span className="text-muted">Whole warehouse</span>}</td>
                        <td className={line.direction === "increase" ? "px-3 py-2 text-success" : "px-3 py-2 text-danger"}>
                          {line.direction === "increase" ? "Increase" : "Decrease"}
                        </td>
                        <td className="px-3 py-2 text-right tabular-nums whitespace-nowrap">{formatQuantity(line.quantity)} {line.product?.unit_code}</td>
                        {showCosts && <td className="px-3 py-2 text-right tabular-nums whitespace-nowrap">{formatMoney(line.unit_cost)}</td>}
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
        <RecordHistory path={`/stock-adjustments/${id}/history`} queryKey={queryKey} />
      </div>

      {dialog?.kind === "edit" && <AdjustmentDialog adjustment={data} onClose={() => setDialog(null)} onSaved={refresh} />}
      {dialog?.kind === "line" && (
        <AdjustmentLineDialog adjustmentId={id} warehouseId={data.warehouse?.id} line={dialog.line} onClose={() => setDialog(null)} onSaved={refresh} />
      )}
      <ConfirmDialog
        open={dialog?.kind === "remove"}
        title="Remove line?"
        message={dialog?.kind === "remove" ? `${dialog.line.product?.part_number ?? "This line"} will be removed.` : ""}
        confirmLabel="Remove"
        loading={action.isPending}
        onConfirm={() => dialog?.kind === "remove" && action.mutate({ kind: "remove", lineId: dialog.line.id })}
        onClose={() => setDialog(null)}
      />
      <ConfirmDialog
        open={dialog?.kind === "submit"}
        title="Submit for approval?"
        message="The adjustment is locked while it waits for an approver. Stock does not change until it is approved."
        confirmLabel="Submit"
        tone="primary"
        loading={action.isPending}
        onConfirm={() => action.mutate({ kind: "submit" })}
        onClose={() => setDialog(null)}
      />
      <ConfirmDialog
        open={dialog?.kind === "approve"}
        title="Approve and post?"
        message="Every line is posted to the stock ledger now, in one step. If any line cannot be posted (for example, not enough stock), nothing is posted."
        confirmLabel="Approve & post"
        tone="primary"
        loading={action.isPending}
        onConfirm={() => action.mutate({ kind: "approve" })}
        onClose={() => setDialog(null)}
      />
      {dialog?.kind === "reject" && (
        <ReasonDialog
          title="Reject adjustment"
          description="The preparer can correct it and submit again. The reason is recorded."
          confirmLabel="Reject"
          loading={action.isPending}
          onConfirm={(reason) => action.mutate({ kind: "reject", reason })}
          onClose={() => setDialog(null)}
        />
      )}
      {dialog?.kind === "cancel" && (
        <ReasonDialog
          title="Cancel adjustment"
          description="A cancelled adjustment cannot be used again."
          confirmLabel="Cancel adjustment"
          loading={action.isPending}
          onConfirm={(reason) => action.mutate({ kind: "cancel", reason })}
          onClose={() => setDialog(null)}
        />
      )}
      {dialog?.kind === "reverse" && (
        <ReasonDialog
          title="Reverse adjustment"
          description="Posts the exact opposite movements; the original posting stays in the ledger. An increase cannot be reversed once that stock has been used. An adjustment can be reversed only once."
          confirmLabel="Reverse"
          loading={action.isPending}
          onConfirm={(reason) => action.mutate({ kind: "reverse", reason })}
          onClose={() => setDialog(null)}
        />
      )}
    </>
  );
}

const lineSchema = z
  .object({
    product: z.custom<PickedProduct | null>((value) => value !== null && value !== undefined, "Choose a product."),
    direction: z.enum(["increase", "decrease"]),
    location_id: z.string(),
    quantity: z.string().trim(),
    unit_cost: z.union([z.literal(""), z.string().trim().regex(AMOUNT_PATTERN, "Up to 4 decimals.")]),
    notes: z.string().max(500),
  })
  .superRefine((values, context) => {
    const problem = quantityError(values.quantity, values.product?.allows_decimal ?? true);
    if (problem) context.addIssue({ code: "custom", message: problem, path: ["quantity"] });
    if (values.direction === "decrease" && values.unit_cost !== "") {
      context.addIssue({ code: "custom", message: "Decreases leave at the average cost.", path: ["unit_cost"] });
    }
  });
type LineValues = z.infer<typeof lineSchema>;

function AdjustmentLineDialog({
  adjustmentId,
  warehouseId,
  line,
  onClose,
  onSaved,
}: {
  adjustmentId: string;
  warehouseId: string | undefined;
  line: StockAdjustmentLine | null;
  onClose: () => void;
  onSaved: () => void;
}) {
  const { can } = useAuth();
  const isCreate = line === null;
  const locations = useWarehouseLocations(can(Permission.WarehousesView) ? warehouseId : undefined);
  const [idempotencyKey] = useState(newIdempotencyKey);
  const [productError, setProductError] = useState<string>();
  const form = useForm<LineValues>({
    resolver: zodResolver(lineSchema),
    defaultValues: {
      product: line?.product
        ? {
            id: line.product.id,
            part_number: line.product.part_number,
            description: line.product.description,
            unit_code: line.product.unit_code,
            allows_decimal: line.product.unit_allows_decimal,
          }
        : null,
      direction: line?.direction ?? "decrease",
      location_id: line?.location?.id ?? "",
      quantity: line ? formatQuantity(line.quantity) : "",
      unit_cost: line?.unit_cost ? formatQuantity(line.unit_cost.amount) : "",
      notes: line?.notes ?? "",
    },
  });
  const { errors, isSubmitting } = form.formState;
  const product = useWatch({ control: form.control, name: "product" });
  const direction = useWatch({ control: form.control, name: "direction" });
  const locationOptions = flattenLocations(locations.data ?? []).filter(
    ({ location }) => location.is_active || location.id === line?.location?.id || direction === "decrease",
  );

  const onSubmit = form.handleSubmit(async (values) => {
    const payload = {
      product_id: values.product?.id,
      direction: values.direction,
      location_id: emptyToNull(values.location_id),
      quantity: values.quantity,
      unit_cost: values.direction === "increase" ? emptyToNull(values.unit_cost) : null,
      notes: emptyToNull(values.notes),
    };
    setProductError(undefined);
    try {
      if (isCreate) {
        await api.post<ApiItem<StockAdjustmentLine>>(`/stock-adjustments/${adjustmentId}/lines`, payload, { idempotencyKey });
      } else {
        await api.put<ApiItem<StockAdjustmentLine>>(`/stock-adjustments/${adjustmentId}/lines/${line.id}`, payload);
      }
      toast.success(isCreate ? "Line added." : "Line updated.");
      onSaved();
      onClose();
    } catch (error) {
      applyApiErrors(error, form.setError, ["direction", "location_id", "quantity", "unit_cost", "notes"]);
      if (isApiError(error)) setProductError(error.fieldError("product_id"));
      else toast.error(errorMessage(error));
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
          <Button type="submit" form="adjustment-line-form" loading={isSubmitting}>{isCreate ? "Add line" : "Save changes"}</Button>
        </>
      }
    >
      <form id="adjustment-line-form" onSubmit={onSubmit} noValidate className="grid gap-4 sm:grid-cols-2">
        <div className="space-y-1.5 sm:col-span-2">
          <span className="block text-sm font-medium text-ink-soft">
            Product<span className="ml-0.5 text-danger" aria-hidden>*</span>
          </span>
          <Controller
            control={form.control}
            name="product"
            render={({ field }) => <ProductPicker value={field.value} onChange={field.onChange} error={productError ?? errors.product?.message} />}
          />
        </div>
        <Field label="Change" required error={errors.direction?.message}>
          {(props) => (
            <Select {...props} {...form.register("direction")}>
              <option value="decrease">Decrease (remove stock)</option>
              <option value="increase">Increase (add stock)</option>
            </Select>
          )}
        </Field>
        <Field label="Location" hint={can(Permission.WarehousesView) ? "Optional." : undefined} error={errors.location_id?.message}>
          {(props) => (
            <Select {...props} {...form.register("location_id")}>
              <option value="">Whole warehouse</option>
              {locationOptions.map(({ location, depth }) => (
                <option key={location.id} value={location.id}>{`${"  ".repeat(depth)}${location.code} — ${location.name}`}</option>
              ))}
            </Select>
          )}
        </Field>
        <Field
          label={`Quantity${product?.unit_code ? ` (${product.unit_code})` : ""}`}
          required
          hint={product && !product.allows_decimal ? "Whole numbers only for this unit." : undefined}
          error={errors.quantity?.message}
        >
          {(props) => <Input {...props} inputMode="decimal" {...form.register("quantity")} />}
        </Field>
        {direction === "increase" && (
          <Field
            label="Unit cost (LKR)"
            hint="Used only if the product has no stock anywhere when the adjustment is approved; otherwise the current average cost applies."
            error={errors.unit_cost?.message}
          >
            {(props) => <Input {...props} inputMode="decimal" placeholder="0.00" {...form.register("unit_cost")} />}
          </Field>
        )}
        <Field label="Notes" className="sm:col-span-2" error={errors.notes?.message}>
          {(props) => <Input {...props} {...form.register("notes")} />}
        </Field>
      </form>
    </Dialog>
  );
}
