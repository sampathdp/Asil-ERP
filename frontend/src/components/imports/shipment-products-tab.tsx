"use client";

import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Plus, Trash2 } from "lucide-react";
import { useState } from "react";
import { toast } from "sonner";
import { Amount, ErrorSummary, LField } from "@/components/imports/imports-bits";
import { Button } from "@/components/ui/button";
import { Input, Select } from "@/components/ui/form-controls";
import { Card, CardHeader } from "@/components/ui/surface";
import { api, isApiError } from "@/lib/api/client";
import type { ApiItem } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { errorMessage } from "@/lib/forms";
import type { Shipment } from "@/lib/imports-types";
import { formatQuantity } from "@/lib/money";
import { Permission } from "@/lib/permissions";
import { isDecimal } from "@/lib/purchasing";

interface OrderLine {
  id: string;
  line_no: number;
  part_number: string;
  description: string;
  quantity_ordered: string;
}
interface OrderDetail {
  id: string;
  number: string;
  lines: OrderLine[];
}

const LOCKED = new Set(["partially_received", "fully_received", "closed", "cancelled", "arrived", "customs_processing", "customs_cleared", "in_transit", "pending_approval"]);

function AddItem({ shipment, onDone }: { shipment: Shipment; onDone: () => void }) {
  const queryClient = useQueryClient();
  const [orderId, setOrderId] = useState(shipment.purchase_orders?.[0]?.id ?? "");
  const [lineId, setLineId] = useState("");
  const [quantity, setQuantity] = useState("");
  const [weight, setWeight] = useState("");
  const [volume, setVolume] = useState("");
  const [packageInfo, setPackageInfo] = useState("");
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [local, setLocal] = useState<string | undefined>();

  const order = useQuery({
    queryKey: ["purchasing", "orders", "detail", orderId],
    queryFn: () => api.get<ApiItem<OrderDetail>>(`/purchasing/purchase-orders/${orderId}`).then((r) => r.data),
    enabled: orderId !== "",
  });

  const mutation = useMutation({
    mutationFn: (body: unknown) => api.post<ApiItem<unknown>>(`/imports/shipments/${shipment.id}/items`, body),
    onSuccess: (response) => {
      toast.success(response.message ?? "Item added.");
      void queryClient.invalidateQueries({ queryKey: ["imports"] });
      onDone();
    },
    onError: (error) => {
      if (isApiError(error) && error.status === 422) setErrors(error.errors);
      else toast.error(errorMessage(error));
    },
  });

  const submit = () => {
    setErrors({});
    setLocal(undefined);
    if (!lineId) return setLocal("Select the order line being shipped.");
    if (!isDecimal(quantity) || Number(quantity) <= 0) return setLocal("Enter a shipped quantity greater than zero.");
    if (weight && !isDecimal(weight)) return setLocal("Weight must be a number.");
    if (volume && !isDecimal(volume)) return setLocal("Volume must be a number.");
    mutation.mutate({ purchase_order_line_id: lineId, quantity_shipped: quantity, weight_kg: weight || null, volume_cbm: volume || null, package_info: packageInfo || null });
  };

  return (
    <div className="space-y-4 border-b border-border p-5">
      <div className="grid gap-4 md:grid-cols-4">
        <LField label="Purchase order" required>
          <Select value={orderId} onChange={(e) => { setOrderId(e.target.value); setLineId(""); }}>
            <option value="">Select an order</option>
            {shipment.purchase_orders?.map((o) => <option key={o.id} value={o.id}>{o.number}</option>)}
          </Select>
        </LField>
        <LField label="Order line" required className="md:col-span-2">
          <Select value={lineId} disabled={!orderId || order.isPending} onChange={(e) => setLineId(e.target.value)}>
            <option value="">{order.isPending && orderId ? "Loading lines…" : "Select a line"}</option>
            {order.data?.lines.map((l) => <option key={l.id} value={l.id}>{l.part_number} · {l.description} (ordered {formatQuantity(l.quantity_ordered)})</option>)}
          </Select>
        </LField>
        <LField label="Quantity shipped" required><Input inputMode="decimal" value={quantity} onChange={(e) => setQuantity(e.target.value)} /></LField>
        <LField label="Weight (kg)" hint="Needed for weight-based allocation."><Input inputMode="decimal" value={weight} onChange={(e) => setWeight(e.target.value)} /></LField>
        <LField label="Volume (CBM)" hint="Needed for volume-based allocation."><Input inputMode="decimal" value={volume} onChange={(e) => setVolume(e.target.value)} /></LField>
        <LField label="Package info" className="md:col-span-2"><Input value={packageInfo} maxLength={150} onChange={(e) => setPackageInfo(e.target.value)} /></LField>
      </div>
      {local && <p className="text-sm text-danger" role="alert">{local}</p>}
      <ErrorSummary errors={errors} />
      <div className="flex gap-2">
        <Button loading={mutation.isPending} onClick={submit}>Add item</Button>
        <Button variant="secondary" onClick={onDone}>Cancel</Button>
      </div>
    </div>
  );
}

/** Items on the shipment with shipped / received / outstanding / excess quantities. */
export function ShipmentProductsTab({ shipment }: { shipment: Shipment }) {
  const { can } = useAuth();
  const queryClient = useQueryClient();
  const [adding, setAdding] = useState(false);
  const editable = can(Permission.ImportShipmentsManageItems) && !LOCKED.has(shipment.status);
  const items = shipment.items ?? [];

  const remove = useMutation({
    mutationFn: (itemId: string) => api.delete<{ message?: string }>(`/imports/shipments/${shipment.id}/items/${itemId}`),
    onSuccess: () => {
      toast.success("Item removed.");
      void queryClient.invalidateQueries({ queryKey: ["imports"] });
    },
    onError: (error) => toast.error(errorMessage(error)),
  });

  return (
    <Card>
      <CardHeader
        title="Shipment products"
        description="Partial shipments are allowed. Received quantities come from posted goods received notes linked to this shipment."
        actions={editable && !adding && <Button variant="secondary" icon={<Plus className="size-4" />} onClick={() => setAdding(true)} disabled={(shipment.purchase_orders?.length ?? 0) === 0}>Add item</Button>}
      />
      {adding && <AddItem shipment={shipment} onDone={() => setAdding(false)} />}
      {items.length === 0 ? (
        <p className="px-5 py-4 text-sm text-muted">No items yet. Link a purchase order, then add the lines being shipped.</p>
      ) : (
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="border-b border-border text-left text-xs uppercase text-muted">
              <tr>
                <th className="px-4 py-2">#</th><th className="px-4 py-2">Product</th><th className="px-4 py-2">Order</th>
                <th className="px-4 py-2 text-right">Ordered</th><th className="px-4 py-2 text-right">Shipped</th><th className="px-4 py-2 text-right">Received</th>
                <th className="px-4 py-2 text-right">Outstanding</th><th className="px-4 py-2 text-right">Excess</th>
                <th className="px-4 py-2 text-right">Unit price</th><th className="px-4 py-2 text-right">Value</th>
                <th className="px-4 py-2 text-right">Weight kg</th><th className="px-4 py-2 text-right">CBM</th><th />
              </tr>
            </thead>
            <tbody className="divide-y divide-border">
              {items.map((i) => (
                <tr key={i.id}>
                  <td className="px-4 py-2 text-muted">{i.line_no}</td>
                  <td className="px-4 py-2"><span className="font-mono text-xs">{i.part_number}</span> {i.description}</td>
                  <td className="px-4 py-2">{i.purchase_order ?? "—"}</td>
                  <td className="px-4 py-2 text-right tabular-nums">{formatQuantity(i.quantity_ordered)}</td>
                  <td className="px-4 py-2 text-right tabular-nums">{formatQuantity(i.quantity_shipped)}</td>
                  <td className="px-4 py-2 text-right tabular-nums">{i.quantity_received === null ? "—" : formatQuantity(i.quantity_received)}</td>
                  <td className="px-4 py-2 text-right tabular-nums">{i.quantity_outstanding === null ? "—" : formatQuantity(i.quantity_outstanding)}</td>
                  <td className={`px-4 py-2 text-right tabular-nums ${i.quantity_excess && Number(i.quantity_excess) > 0 ? "font-medium text-danger" : ""}`}>{i.quantity_excess === null ? "—" : formatQuantity(i.quantity_excess)}</td>
                  <td className="px-4 py-2 text-right"><Amount value={i.unit_price} /> <span className="text-xs text-muted">{i.currency_code}</span></td>
                  <td className="px-4 py-2 text-right"><Amount value={i.line_value} /></td>
                  <td className="px-4 py-2 text-right tabular-nums">{i.weight_kg ?? "—"}</td>
                  <td className="px-4 py-2 text-right tabular-nums">{i.volume_cbm ?? "—"}</td>
                  <td className="px-4 py-2 text-right">
                    {editable && <Button variant="ghost" size="sm" aria-label={`Remove ${i.part_number}`} loading={remove.isPending && remove.variables === i.id} icon={<Trash2 className="size-4" />} onClick={() => remove.mutate(i.id)} />}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </Card>
  );
}
