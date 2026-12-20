"use client";

import { useMutation, useQueryClient } from "@tanstack/react-query";
import { Plus, Trash2 } from "lucide-react";
import { useState } from "react";
import { toast } from "sonner";
import { LField } from "@/components/purchasing/purchasing-bits";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Checkbox, Input, Select } from "@/components/ui/form-controls";
import { api, newIdempotencyKey } from "@/lib/api/client";
import { dispositions, type Disposition } from "@/lib/customer-returns";
import type { CustomerReturn, ReturnLine } from "@/lib/customer-returns-types";
import { errorMessage } from "@/lib/forms";
import { formatQuantity } from "@/lib/money";
import { fromUnits, isDecimal, toUnits } from "@/lib/purchasing";
import { useWarehouseLocations } from "@/app/(app)/warehouses/[id]/warehouse-locations";

/** Records what physically arrived. Only the received quantity changes; no stock moves. */
export function ReceiveDialog({ doc, onClose }: { doc: CustomerReturn; onClose: () => void }) {
  const queryClient = useQueryClient();
  const [idempotencyKey] = useState(newIdempotencyKey);
  const lines = doc.lines ?? [];
  const [quantities, setQuantities] = useState<Record<string, string>>(Object.fromEntries(lines.map((l) => [l.id, l.quantity_requested])));
  const invalid = lines.some((l) => !isDecimal(quantities[l.id] ?? "") || toUnits(quantities[l.id] ?? "0") > toUnits(l.quantity_requested));

  const mutation = useMutation({
    mutationFn: () => api.post<{ message?: string }>(`/customer-returns/${doc.id}/receive`, { lines: lines.map((l) => ({ id: l.id, quantity_received: quantities[l.id] })) }, { idempotencyKey }),
    onSuccess: (r) => {
      toast.success(r.message ?? "Goods received.");
      void queryClient.invalidateQueries({ queryKey: ["customer-returns"] });
      onClose();
    },
    onError: (e) => toast.error(errorMessage(e)),
  });

  return (
    <Dialog
      open
      onClose={onClose}
      title={`Receive goods: ${doc.number}`}
      description="Enter what actually arrived. Anything that did not arrive is released so it can be returned again."
      footer={<><Button variant="secondary" onClick={onClose}>Cancel</Button><Button disabled={invalid} loading={mutation.isPending} onClick={() => mutation.mutate()}>Confirm receipt</Button></>}
    >
      <div className="space-y-3">
        {lines.map((l) => (
          <div key={l.id} className="grid items-end gap-3 sm:grid-cols-12">
            <p className="text-sm sm:col-span-8"><span className="font-mono text-xs">{l.product.part_number}</span> {l.product.description}<span className="block text-xs text-muted">Requested {formatQuantity(l.quantity_requested)}</span></p>
            <LField label="Received" className="sm:col-span-4"><Input inputMode="decimal" value={quantities[l.id] ?? ""} onChange={(e) => setQuantities((q) => ({ ...q, [l.id]: e.target.value }))} /></LField>
          </div>
        ))}
      </div>
    </Dialog>
  );
}

interface DispositionRow { disposition: Disposition; quantity: string; location_id: string }
interface InspectState { rejected: string; notes: string; warranty: boolean; supplierRef: string; rows: DispositionRow[] }

function initialState(l: ReturnLine): InspectState {
  const existing = l.dispositions.map((d) => ({ disposition: d.disposition as Disposition, quantity: d.quantity, location_id: d.location?.id ?? "" }));
  return {
    rejected: l.quantity_rejected,
    notes: l.inspection_notes ?? "",
    warranty: l.warranty_claim,
    supplierRef: l.supplier_return_reference ?? "",
    rows: existing.length > 0 ? existing : [{ disposition: "restock", quantity: l.quantity_received, location_id: "" }],
  };
}

/** Quantity that still needs a disposition: received − rejected − dispositions entered. */
export function unassigned(received: string, state: Pick<InspectState, "rejected" | "rows">): bigint {
  const assigned = state.rows.reduce((sum, r) => sum + (isDecimal(r.quantity) ? toUnits(r.quantity) : BigInt(0)), BigInt(0));
  return toUnits(received) - (isDecimal(state.rejected) ? toUnits(state.rejected) : BigInt(0)) - assigned;
}

/** Inspection: rejected quantity and a disposition for every accepted unit. No stock moves until the return is posted. */
export function InspectDialog({ doc, onClose }: { doc: CustomerReturn; onClose: () => void }) {
  const queryClient = useQueryClient();
  const [idempotencyKey] = useState(newIdempotencyKey);
  const lines = doc.lines ?? [];
  const [state, setState] = useState<Record<string, InspectState>>(Object.fromEntries(lines.map((l) => [l.id, initialState(l)])));
  const locations = useWarehouseLocations(doc.warehouse?.id);
  const holding = (locations.data ?? []).filter((l) => l.is_active && l.is_saleable === false);
  const patch = (id: string, change: Partial<InspectState>) => setState((s) => ({ ...s, [id]: { ...s[id]!, ...change } }));
  const patchRow = (id: string, index: number, change: Partial<DispositionRow>) =>
    setState((s) => ({ ...s, [id]: { ...s[id]!, rows: s[id]!.rows.map((r, i) => (i === index ? { ...r, ...change } : r)) } }));

  const incomplete = lines.some((l) => {
    const s = state[l.id]!;
    const needsLocation = s.rows.some((r) => dispositions.find((d) => d.value === r.disposition)?.needsLocation && r.location_id === "");
    return unassigned(l.quantity_received, s) !== BigInt(0) || needsLocation || !isDecimal(s.rejected);
  });

  const mutation = useMutation({
    mutationFn: () =>
      api.post<{ message?: string }>(
        `/customer-returns/${doc.id}/inspect`,
        {
          lines: lines.map((l) => {
            const s = state[l.id]!;
            return {
              id: l.id,
              quantity_rejected: s.rejected,
              inspection_notes: s.notes || null,
              warranty_claim: s.warranty,
              supplier_return_reference: s.supplierRef || null,
              dispositions: s.rows.filter((r) => isDecimal(r.quantity) && toUnits(r.quantity) > BigInt(0)).map((r) => ({ disposition: r.disposition, quantity: r.quantity, location_id: r.location_id || null })),
            };
          }),
        },
        { idempotencyKey },
      ),
    onSuccess: (r) => {
      toast.success(r.message ?? "Inspection saved.");
      void queryClient.invalidateQueries({ queryKey: ["customer-returns"] });
      onClose();
    },
    onError: (e) => toast.error(errorMessage(e)),
  });

  return (
    <Dialog
      open
      onClose={onClose}
      size="lg"
      title={`Inspect goods: ${doc.number}`}
      description="Reject what cannot be accepted, then say where every accepted unit goes. Stock only moves when the return is posted, by someone other than the inspector."
      footer={<><Button variant="secondary" onClick={onClose}>Cancel</Button><Button disabled={incomplete} loading={mutation.isPending} onClick={() => mutation.mutate()}>Save inspection</Button></>}
    >
      <div className="space-y-6">
        {lines.map((l) => {
          const s = state[l.id]!;
          const left = unassigned(l.quantity_received, s);
          return (
            <section key={l.id} className="space-y-3 rounded-control border border-border p-4">
              <p className="text-sm"><span className="font-mono text-xs">{l.product.part_number}</span> {l.product.description}<span className="ml-2 text-muted">Received {formatQuantity(l.quantity_received)}</span></p>
              <div className="grid gap-3 sm:grid-cols-3">
                <LField label="Rejected quantity"><Input inputMode="decimal" value={s.rejected} onChange={(e) => patch(l.id, { rejected: e.target.value })} /></LField>
                <LField label="Inspection notes" className="sm:col-span-2"><Input value={s.notes} maxLength={500} onChange={(e) => patch(l.id, { notes: e.target.value })} /></LField>
              </div>
              <div className="space-y-2">
                {s.rows.map((r, index) => {
                  const meta = dispositions.find((d) => d.value === r.disposition);
                  return (
                    <div key={index} className="grid items-end gap-2 sm:grid-cols-12">
                      <LField label="Disposition" className="sm:col-span-4">
                        <Select value={r.disposition} onChange={(e) => patchRow(l.id, index, { disposition: e.target.value as Disposition, location_id: "" })}>
                          {dispositions.map((d) => <option key={d.value} value={d.value}>{d.label}</option>)}
                        </Select>
                      </LField>
                      <LField label="Quantity" className="sm:col-span-2"><Input inputMode="decimal" value={r.quantity} onChange={(e) => patchRow(l.id, index, { quantity: e.target.value })} /></LField>
                      <LField label="Location" hint={meta?.needsLocation && holding.length === 0 ? "No non-saleable location exists in this warehouse." : undefined} className="sm:col-span-5">
                        <Select disabled={!meta?.needsLocation} value={r.location_id} onChange={(e) => patchRow(l.id, index, { location_id: e.target.value })}>
                          <option value="">{meta?.needsLocation ? "Select a non-saleable location" : "Saleable stock"}</option>
                          {holding.map((loc) => <option key={loc.id} value={loc.id}>{loc.code} · {loc.name}</option>)}
                        </Select>
                      </LField>
                      <Button className="sm:col-span-1" variant="ghost" size="sm" aria-label="Remove disposition" icon={<Trash2 className="size-4" />} disabled={s.rows.length === 1} onClick={() => patch(l.id, { rows: s.rows.filter((_, i) => i !== index) })} />
                    </div>
                  );
                })}
                <div className="flex flex-wrap items-center gap-3">
                  <Button variant="secondary" size="sm" icon={<Plus className="size-4" />} onClick={() => patch(l.id, { rows: [...s.rows, { disposition: "restock", quantity: "", location_id: "" }] })}>Add disposition</Button>
                  <span className={left === BigInt(0) ? "text-sm text-success" : "text-sm text-danger"}>{left === BigInt(0) ? "Every accepted unit has a disposition." : `${fromUnits(left)} still to assign.`}</span>
                </div>
              </div>
              <div className="grid gap-3 sm:grid-cols-2">
                <label className="flex items-center gap-2 text-sm"><Checkbox checked={s.warranty} onChange={(e) => patch(l.id, { warranty: e.target.checked })} /> Warranty claim</label>
                <LField label="Supplier return reference" hint="Only a reference. No supplier return is created."><Input value={s.supplierRef} maxLength={100} onChange={(e) => patch(l.id, { supplierRef: e.target.value })} /></LField>
              </div>
            </section>
          );
        })}
      </div>
    </Dialog>
  );
}
