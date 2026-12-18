"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { ArrowRight, Ban, CheckCircle2, PackageCheck, PackageX, Pencil, Plus, Send, Trash2, Truck, XCircle } from "lucide-react";
import Link from "next/link";
import { useState } from "react";
import { Controller, useForm, useWatch } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { TransferStatusBadge } from "@/components/inventory/inventory-badges";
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
import type { ApiItem, StockTransfer, StockTransferLine } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { applyApiErrors, emptyToNull, errorMessage } from "@/lib/forms";
import { compareQuantities, quantityError } from "@/lib/inventory";
import { formatMoney, formatQuantity } from "@/lib/money";
import { Permission } from "@/lib/permissions";
import { formatDate, formatDateTime } from "@/lib/utils";
import { flattenLocations, useWarehouseLocations } from "../../warehouses/[id]/warehouse-locations";
import { TransferDialog } from "../stock-transfers-view";

export function StockTransferView({ id }: { id: string }) {
  return (
    <RequirePermission anyOf={[Permission.StockTransfersView]}>
      <TransferDetail id={id} />
    </RequirePermission>
  );
}

type Action = "submit" | "approve" | "reject" | "cancel" | "dispatch" | "close-short";
type OpenDialog =
  | { kind: "edit" }
  | { kind: "line"; line: StockTransferLine | null }
  | { kind: "remove"; line: StockTransferLine }
  | { kind: "receive" }
  | { kind: Action }
  | null;

const POSTING_ACTIONS: readonly Action[] = ["dispatch", "close-short"];

function TransferDetail({ id }: { id: string }) {
  const { can } = useAuth();
  const queryClient = useQueryClient();
  const [dialog, setDialog] = useState<OpenDialog>(null);
  const [idempotencyKey, setIdempotencyKey] = useState(newIdempotencyKey);
  const queryKey = ["stock-transfers", "detail", id] as const;
  const transfer = useQuery({
    queryKey,
    queryFn: () => api.get<ApiItem<StockTransfer>>(`/stock-transfers/${id}`).then((response) => response.data),
  });

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ["stock-transfers"] });
    void queryClient.invalidateQueries({ queryKey: ["inventory"] });
  };

  const action = useMutation({
    mutationFn: (request: { kind: Action; reason?: string } | { kind: "remove"; lineId: string }) => {
      if (request.kind === "remove") return api.delete<ApiItem<unknown>>(`/stock-transfers/${id}/lines/${request.lineId}`);
      return api.post<ApiItem<unknown>>(
        `/stock-transfers/${id}/${request.kind}`,
        request.reason === undefined ? undefined : { reason: request.reason },
        POSTING_ACTIONS.includes(request.kind) ? { idempotencyKey } : undefined,
      );
    },
    onSuccess: (response) => {
      toast.success(response.message ?? "Done.");
      setDialog(null);
      setIdempotencyKey(newIdempotencyKey());
      refresh();
    },
    onError: (error) => {
      setIdempotencyKey(newIdempotencyKey());
      toastPostingError(error);
    },
  });

  if (transfer.isPending) return <Spinner label="Loading transfer" />;
  if (transfer.error) return <ErrorState error={transfer.error} onRetry={() => transfer.refetch()} />;
  const data = transfer.data;
  const lines = data.lines ?? [];
  const receipts = data.receipts ?? [];
  const status = data.status;
  const editable = (status === "draft" || status === "rejected") && can(Permission.StockTransfersCreate);
  const cancellable = ["draft", "submitted", "rejected", "approved"].includes(status) && can(Permission.StockTransfersCreate);
  const inTransit = status === "dispatched" || status === "partially_received";
  const showCosts = can(Permission.InventoryViewCosts);
  const ledger = can(Permission.InventoryViewLedger);
  const sameWarehouse = data.source_warehouse?.id === data.destination_warehouse?.id;
  const postingLink = (posting: { id: string; reference_number: string } | null | undefined) =>
    posting ? (ledger ? <Link href={`/inventory/postings/${posting.id}`} className="font-mono text-primary hover:underline">{posting.reference_number}</Link> : posting.reference_number) : "—";

  return (
    <>
      <PageHeader
        title={`Transfer ${data.number}`}
        description={`${data.source_warehouse?.name ?? ""} → ${data.destination_warehouse?.name ?? ""} · ${formatDate(data.transaction_date)}`}
        actions={
          <div className="flex flex-wrap gap-2">
            {editable && (
              <>
                <Button variant="secondary" icon={<Pencil className="size-4" />} onClick={() => setDialog({ kind: "edit" })}>Edit</Button>
                <Button icon={<Send className="size-4" />} onClick={() => setDialog({ kind: "submit" })} disabled={lines.length === 0}>Submit for approval</Button>
              </>
            )}
            {status === "submitted" && can(Permission.StockTransfersApprove) && (
              <>
                <Button icon={<CheckCircle2 className="size-4" />} onClick={() => setDialog({ kind: "approve" })}>Approve</Button>
                <Button variant="secondary" icon={<XCircle className="size-4" />} onClick={() => setDialog({ kind: "reject" })}>Reject</Button>
              </>
            )}
            {status === "approved" && can(Permission.StockTransfersDispatch) && (
              <Button icon={<Truck className="size-4" />} onClick={() => setDialog({ kind: "dispatch" })}>Dispatch</Button>
            )}
            {inTransit && can(Permission.StockTransfersReceive) && (
              <Button icon={<PackageCheck className="size-4" />} onClick={() => setDialog({ kind: "receive" })}>Receive</Button>
            )}
            {inTransit && can(Permission.StockTransfersApprove) && (
              <Button variant="danger" icon={<PackageX className="size-4" />} onClick={() => setDialog({ kind: "close-short" })}>Close short</Button>
            )}
            {cancellable && <Button variant="ghost" icon={<Ban className="size-4" />} onClick={() => setDialog({ kind: "cancel" })}>Cancel transfer</Button>}
          </div>
        }
      />
      <div className="grid gap-6 lg:grid-cols-3">
        <div className="space-y-6 lg:col-span-2">
          <Card>
            <CardHeader title="Transfer" actions={<TransferStatusBadge status={status} />} />
            <DetailList
              items={[
                {
                  label: "Route",
                  value: (
                    <span className="inline-flex items-center gap-1.5">
                      {data.source_warehouse?.name}
                      <ArrowRight className="size-3.5 text-muted" aria-label="to" />
                      {data.destination_warehouse?.name}
                    </span>
                  ),
                },
                { label: "Transfer date", value: formatDate(data.transaction_date) },
                { label: "Created by", value: data.created_by?.name ?? "—" },
                { label: "Approved", value: data.approved_by ? `${data.approved_by.name}, ${formatDateTime(data.approved_at)}` : "—" },
                { label: "Dispatched", value: data.dispatched_by ? `${data.dispatched_by.name}, ${formatDateTime(data.dispatched_at)}` : "—" },
                { label: "Dispatch posting", value: postingLink(data.dispatch_posting) },
                ...(data.closed_by ? [{ label: "Closed short", value: `${data.closed_by.name}, ${formatDateTime(data.closed_at)}` }] : []),
                ...(data.loss_posting ? [{ label: "Shortage posting", value: postingLink(data.loss_posting) }] : []),
                ...(data.completed_at ? [{ label: "Completed", value: formatDateTime(data.completed_at) }] : []),
                ...(data.status_reason ? [{ label: "Status reason", value: data.status_reason }] : []),
                { label: "Notes", value: orDash(data.notes) },
              ]}
            />
          </Card>
          <Card>
            <CardHeader
              title={`Lines (${lines.length})`}
              description={inTransit ? "Outstanding quantities are in transit: no longer at the source, not yet at the destination." : undefined}
              actions={editable && <Button size="sm" icon={<Plus className="size-4" />} onClick={() => setDialog({ kind: "line", line: null })}>Add line</Button>}
            />
            {lines.length === 0 ? (
              <p className="px-5 py-6 text-sm text-muted">No lines yet. Add each product to move.</p>
            ) : (
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead className="bg-surface-muted text-left text-xs text-muted">
                    <tr>
                      <th className="px-5 py-2 font-medium">Product</th>
                      <th className="px-3 py-2 font-medium">From → to location</th>
                      <th className="px-3 py-2 text-right font-medium">Quantity</th>
                      <th className="px-3 py-2 text-right font-medium">Received</th>
                      <th className="px-3 py-2 text-right font-medium">Short</th>
                      <th className="px-3 py-2 text-right font-medium">Outstanding</th>
                      {showCosts && <th className="px-3 py-2 text-right font-medium">Dispatch cost</th>}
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
                        <td className="px-3 py-2 whitespace-nowrap">
                          {line.source_location?.code ?? <span className="text-muted">Whole</span>}
                          <span className="text-muted"> → </span>
                          {line.destination_location?.code ?? <span className="text-muted">Whole</span>}
                        </td>
                        <td className="px-3 py-2 text-right tabular-nums whitespace-nowrap">{formatQuantity(line.quantity)} {line.product?.unit_code}</td>
                        <td className="px-3 py-2 text-right tabular-nums">{formatQuantity(line.received_quantity)}</td>
                        <td className="px-3 py-2 text-right tabular-nums">{formatQuantity(line.lost_quantity)}</td>
                        <td className="px-3 py-2 text-right font-medium tabular-nums">{formatQuantity(line.outstanding_quantity)}</td>
                        {showCosts && <td className="px-3 py-2 text-right tabular-nums whitespace-nowrap">{formatMoney(line.dispatch_unit_cost)}</td>}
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
          {receipts.length > 0 && (
            <Card>
              <CardHeader title={`Receipts (${receipts.length})`} />
              <ul className="divide-y divide-border">
                {receipts.map((receipt) => (
                  <li key={receipt.id} className="px-5 py-3 text-sm">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                      <span>
                        {receipt.posting_id && ledger ? (
                          <Link href={`/inventory/postings/${receipt.posting_id}`} className="font-mono font-medium text-primary hover:underline">{receipt.reference_number}</Link>
                        ) : (
                          <span className="font-mono font-medium">{receipt.reference_number}</span>
                        )}
                        <span className="text-muted"> · {receipt.received_by?.name ?? "—"}</span>
                      </span>
                      <time className="text-xs text-muted" dateTime={receipt.received_at}>{formatDateTime(receipt.received_at)}</time>
                    </div>
                    <p className="mt-1 text-xs text-muted">
                      {(receipt.lines ?? [])
                        .map((received) => {
                          const line = lines.find((candidate) => candidate.id === received.line_id);
                          return `${line?.product?.part_number ?? "?"} × ${formatQuantity(received.quantity)}`;
                        })
                        .join(", ")}
                      {receipt.notes ? ` — ${receipt.notes}` : ""}
                    </p>
                  </li>
                ))}
              </ul>
            </Card>
          )}
        </div>
        <RecordHistory path={`/stock-transfers/${id}/history`} queryKey={queryKey} />
      </div>

      {dialog?.kind === "edit" && <TransferDialog transfer={data} onClose={() => setDialog(null)} onSaved={refresh} />}
      {dialog?.kind === "line" && (
        <TransferLineDialog
          transferId={id}
          sourceWarehouseId={data.source_warehouse?.id}
          destinationWarehouseId={data.destination_warehouse?.id}
          sameWarehouse={sameWarehouse}
          line={dialog.line}
          onClose={() => setDialog(null)}
          onSaved={refresh}
        />
      )}
      {dialog?.kind === "receive" && <ReceiveDialog transferId={id} lines={lines} onClose={() => setDialog(null)} onSaved={refresh} />}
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
        message="The transfer is locked while it waits for approval."
        confirmLabel="Submit"
        tone="primary"
        loading={action.isPending}
        onConfirm={() => action.mutate({ kind: "submit" })}
        onClose={() => setDialog(null)}
      />
      <ConfirmDialog
        open={dialog?.kind === "approve"}
        title="Approve transfer?"
        message="Nothing moves yet: the source warehouse dispatches the stock next."
        confirmLabel="Approve"
        tone="primary"
        loading={action.isPending}
        onConfirm={() => action.mutate({ kind: "approve" })}
        onClose={() => setDialog(null)}
      />
      <ConfirmDialog
        open={dialog?.kind === "dispatch"}
        title="Dispatch the full quantities?"
        message="Every line leaves the source warehouse now, at the current average cost, and is in transit until received. If any line lacks stock, nothing is dispatched."
        confirmLabel="Dispatch"
        tone="primary"
        loading={action.isPending}
        onConfirm={() => action.mutate({ kind: "dispatch" })}
        onClose={() => setDialog(null)}
      />
      {dialog?.kind === "reject" && (
        <ReasonDialog
          title="Reject transfer"
          description="The preparer can correct it and submit again."
          confirmLabel="Reject"
          loading={action.isPending}
          onConfirm={(reason) => action.mutate({ kind: "reject", reason })}
          onClose={() => setDialog(null)}
        />
      )}
      {dialog?.kind === "cancel" && (
        <ReasonDialog
          title="Cancel transfer"
          description="Only transfers that have not been dispatched can be cancelled."
          confirmLabel="Cancel transfer"
          loading={action.isPending}
          onConfirm={(reason) => action.mutate({ kind: "cancel", reason })}
          onClose={() => setDialog(null)}
        />
      )}
      {dialog?.kind === "close-short" && (
        <ReasonDialog
          title="Close transfer short"
          description="Everything still outstanding is written off as a transfer shortage at its dispatch cost, and the transfer is closed. This cannot be undone."
          confirmLabel="Close short"
          loading={action.isPending}
          onConfirm={(reason) => action.mutate({ kind: "close-short", reason })}
          onClose={() => setDialog(null)}
        />
      )}
    </>
  );
}

function ReceiveDialog({ transferId, lines, onClose, onSaved }: { transferId: string; lines: StockTransferLine[]; onClose: () => void; onSaved: () => void }) {
  const outstanding = lines.filter((line) => compareQuantities(line.outstanding_quantity, "0") > 0);
  const [quantities, setQuantities] = useState<Record<string, string>>(() =>
    Object.fromEntries(outstanding.map((line) => [line.id, formatQuantity(line.outstanding_quantity)])),
  );
  const [notes, setNotes] = useState("");
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);
  const [idempotencyKey] = useState(newIdempotencyKey);

  const submit = async () => {
    const found: Record<string, string> = {};
    const received: { line_id: string; quantity: string }[] = [];
    for (const line of outstanding) {
      const value = (quantities[line.id] ?? "").trim();
      if (value === "" || /^0+(\.0+)?$/.test(value)) continue;
      const problem = quantityError(value, line.product?.unit_allows_decimal ?? true);
      if (problem) found[line.id] = problem;
      else if (compareQuantities(value, line.outstanding_quantity) > 0) found[line.id] = `At most ${formatQuantity(line.outstanding_quantity)} is outstanding.`;
      else received.push({ line_id: line.id, quantity: value });
    }
    setErrors(found);
    if (Object.keys(found).length > 0) return;
    if (received.length === 0) {
      toast.error("Enter the quantity received on at least one line.");
      return;
    }
    setSaving(true);
    try {
      const response = await api.post<ApiItem<unknown>>(`/stock-transfers/${transferId}/receipts`, { lines: received, notes: emptyToNull(notes) }, { idempotencyKey });
      toast.success(response.message ?? "Receipt recorded.");
      onSaved();
      onClose();
    } catch (error) {
      toastPostingError(error);
    } finally {
      setSaving(false);
    }
  };

  return (
    <Dialog
      open
      onClose={onClose}
      size="lg"
      title="Receive stock"
      description="Enter what actually arrived. Anything not received stays in transit for a later receipt, or can be closed short."
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button onClick={submit} loading={saving}>Record receipt</Button>
        </>
      }
    >
      <div className="space-y-4">
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="text-left text-xs text-muted">
              <tr>
                <th className="py-2 pr-3 font-medium">Product</th>
                <th className="px-3 py-2 text-right font-medium">Outstanding</th>
                <th className="py-2 pl-3 font-medium">Received now</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-border">
              {outstanding.map((line) => (
                <tr key={line.id}>
                  <td className="py-2 pr-3">
                    <span className="font-mono font-medium">{line.product?.part_number}</span>
                    <p className="text-xs text-muted">{line.product?.description}</p>
                  </td>
                  <td className="px-3 py-2 text-right tabular-nums whitespace-nowrap">{formatQuantity(line.outstanding_quantity)} {line.product?.unit_code}</td>
                  <td className="py-2 pl-3">
                    <Input
                      aria-label={`Quantity received for ${line.product?.part_number ?? "line"}`}
                      aria-invalid={Boolean(errors[line.id])}
                      inputMode="decimal"
                      className="w-32"
                      value={quantities[line.id] ?? ""}
                      onChange={(event) => setQuantities((current) => ({ ...current, [line.id]: event.target.value }))}
                    />
                    {errors[line.id] && <p className="mt-1 text-xs text-danger" role="alert">{errors[line.id]}</p>}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <Field label="Notes">
          {(props) => <Input {...props} value={notes} onChange={(event) => setNotes(event.target.value)} />}
        </Field>
      </div>
    </Dialog>
  );
}

const lineSchema = z
  .object({
    product: z.custom<PickedProduct | null>((value) => value !== null && value !== undefined, "Choose a product."),
    source_location_id: z.string(),
    destination_location_id: z.string(),
    quantity: z.string().trim(),
    notes: z.string().max(500),
  })
  .superRefine((values, context) => {
    const problem = quantityError(values.quantity, values.product?.allows_decimal ?? true);
    if (problem) context.addIssue({ code: "custom", message: problem, path: ["quantity"] });
  });
type LineValues = z.infer<typeof lineSchema>;

function TransferLineDialog({
  transferId,
  sourceWarehouseId,
  destinationWarehouseId,
  sameWarehouse,
  line,
  onClose,
  onSaved,
}: {
  transferId: string;
  sourceWarehouseId: string | undefined;
  destinationWarehouseId: string | undefined;
  sameWarehouse: boolean;
  line: StockTransferLine | null;
  onClose: () => void;
  onSaved: () => void;
}) {
  const { can } = useAuth();
  const canSeeLocations = can(Permission.WarehousesView);
  const isCreate = line === null;
  const sourceLocations = useWarehouseLocations(canSeeLocations ? sourceWarehouseId : undefined);
  const destinationLocations = useWarehouseLocations(canSeeLocations && !sameWarehouse ? destinationWarehouseId : undefined);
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
      source_location_id: line?.source_location?.id ?? "",
      destination_location_id: line?.destination_location?.id ?? "",
      quantity: line ? formatQuantity(line.quantity) : "",
      notes: line?.notes ?? "",
    },
  });
  const { errors, isSubmitting } = form.formState;
  const product = useWatch({ control: form.control, name: "product" });
  const sourceOptions = flattenLocations(sourceLocations.data ?? []);
  const destinationOptions = flattenLocations((sameWarehouse ? sourceLocations.data : destinationLocations.data) ?? []).filter(
    ({ location }) => location.is_active || location.id === line?.destination_location?.id,
  );

  const onSubmit = form.handleSubmit(async (values) => {
    const payload = {
      product_id: values.product?.id,
      source_location_id: emptyToNull(values.source_location_id),
      destination_location_id: emptyToNull(values.destination_location_id),
      quantity: values.quantity,
      notes: emptyToNull(values.notes),
    };
    setProductError(undefined);
    try {
      if (isCreate) {
        await api.post<ApiItem<StockTransferLine>>(`/stock-transfers/${transferId}/lines`, payload, { idempotencyKey });
      } else {
        await api.put<ApiItem<StockTransferLine>>(`/stock-transfers/${transferId}/lines/${line.id}`, payload);
      }
      toast.success(isCreate ? "Line added." : "Line updated.");
      onSaved();
      onClose();
    } catch (error) {
      applyApiErrors(error, form.setError, ["source_location_id", "destination_location_id", "quantity", "notes"]);
      if (isApiError(error)) setProductError(error.fieldError("product_id"));
      else toast.error(errorMessage(error));
    }
  });

  const locationOptions = (options: ReturnType<typeof flattenLocations>) => [
    <option key="" value="">Whole warehouse</option>,
    ...options.map(({ location, depth }) => (
      <option key={location.id} value={location.id}>{`${"\u00a0\u00a0".repeat(depth)}${location.code} — ${location.name}`}</option>
    )),
  ];

  return (
    <Dialog
      open
      onClose={onClose}
      size="lg"
      title={isCreate ? "Add line" : "Edit line"}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" form="transfer-line-form" loading={isSubmitting}>{isCreate ? "Add line" : "Save changes"}</Button>
        </>
      }
    >
      <form id="transfer-line-form" onSubmit={onSubmit} noValidate className="grid gap-4 sm:grid-cols-2">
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
        <Field label="From location" error={errors.source_location_id?.message}>
          {(props) => <Select {...props} {...form.register("source_location_id")}>{locationOptions(sourceOptions)}</Select>}
        </Field>
        <Field label="To location" hint={sameWarehouse ? "Must differ from the source location." : undefined} error={errors.destination_location_id?.message}>
          {(props) => <Select {...props} {...form.register("destination_location_id")}>{locationOptions(destinationOptions)}</Select>}
        </Field>
        <Field
          label={`Quantity${product?.unit_code ? ` (${product.unit_code})` : ""}`}
          required
          hint={product && !product.allows_decimal ? "Whole numbers only for this unit." : undefined}
          error={errors.quantity?.message}
        >
          {(props) => <Input {...props} inputMode="decimal" {...form.register("quantity")} />}
        </Field>
        <Field label="Notes" error={errors.notes?.message}>
          {(props) => <Input {...props} {...form.register("notes")} />}
        </Field>
      </form>
    </Dialog>
  );
}
