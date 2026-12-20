"use client";

import { useMutation, useQuery } from "@tanstack/react-query";
import { useRouter } from "next/navigation";
import { useState } from "react";
import { toast } from "sonner";
import { ErrorSummary, LField } from "@/components/imports/imports-bits";
import { RequirePermission } from "@/components/layout/require-permission";
import { SupplierSelect } from "@/components/purchasing/purchasing-bits";
import { Button } from "@/components/ui/button";
import { Input, Select, Textarea } from "@/components/ui/form-controls";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { api, isApiError } from "@/lib/api/client";
import type { ApiItem } from "@/lib/api/types";
import { errorMessage } from "@/lib/forms";
import { useWarehouseOptions } from "@/lib/hooks/use-options";
import { shipmentTypes } from "@/lib/imports";
import type { Shipment } from "@/lib/imports-types";
import { Permission } from "@/lib/permissions";

type Values = Record<
  | "name" | "supplier_id" | "destination_warehouse_id" | "shipment_type" | "shipping_method" | "origin_country" | "origin_port"
  | "destination_country" | "destination_port" | "booking_date" | "dispatch_date" | "estimated_arrival_date" | "freight_forwarder"
  | "shipping_agent" | "tracking_reference" | "bill_of_lading_number" | "airway_bill_number" | "container_number" | "notes" | "internal_remarks",
  string
>;

const blank: Values = {
  name: "", supplier_id: "", destination_warehouse_id: "", shipment_type: "sea", shipping_method: "", origin_country: "", origin_port: "",
  destination_country: "LK", destination_port: "", booking_date: "", dispatch_date: "", estimated_arrival_date: "", freight_forwarder: "",
  shipping_agent: "", tracking_reference: "", bill_of_lading_number: "", airway_bill_number: "", container_number: "", notes: "", internal_remarks: "",
};

function fromShipment(s: Shipment): Values {
  return {
    ...blank,
    name: s.name, supplier_id: s.supplier?.id ?? "", destination_warehouse_id: s.warehouse?.id ?? "", shipment_type: s.shipment_type,
    shipping_method: s.shipping_method ?? "", origin_country: s.origin_country ?? "", origin_port: s.origin_port ?? "",
    destination_country: s.destination_country ?? "", destination_port: s.destination_port ?? "", booking_date: s.booking_date ?? "",
    dispatch_date: s.dispatch_date ?? "", estimated_arrival_date: s.estimated_arrival_date ?? "", freight_forwarder: s.freight_forwarder ?? "",
    shipping_agent: s.shipping_agent ?? "", tracking_reference: s.tracking_reference ?? "", bill_of_lading_number: s.bill_of_lading_number ?? "",
    airway_bill_number: s.airway_bill_number ?? "", container_number: s.container_number ?? "", notes: s.notes ?? "", internal_remarks: s.internal_remarks ?? "",
  };
}

function Form({ existing }: { existing?: Shipment }) {
  const router = useRouter();
  const warehouses = useWarehouseOptions();
  const [v, setV] = useState<Values>(existing ? fromShipment(existing) : blank);
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [local, setLocal] = useState<string | undefined>();
  const set = (key: keyof Values) => (e: { target: { value: string } }) => setV((c) => ({ ...c, [key]: e.target.value }));

  const mutation = useMutation({
    mutationFn: (body: Record<string, unknown>) =>
      existing ? api.put<ApiItem<Shipment>>(`/imports/shipments/${existing.id}`, body) : api.post<ApiItem<Shipment>>("/imports/shipments", body),
    onSuccess: (response) => {
      toast.success(response.message ?? "Saved.");
      router.push(`/imports/shipments/${response.data.id}`);
    },
    onError: (error) => {
      if (isApiError(error) && error.status === 422) setErrors(error.errors);
      else toast.error(errorMessage(error));
    },
  });

  const submit = () => {
    setErrors({});
    setLocal(undefined);
    if (v.name.trim() === "") return setLocal("Give the shipment a name.");
    if (!existing && !v.supplier_id) return setLocal("Select a supplier.");
    if (!v.destination_warehouse_id) return setLocal("Select the destination warehouse.");
    if (v.booking_date && v.dispatch_date && v.dispatch_date < v.booking_date) return setLocal("Dispatch cannot be before booking.");
    if (v.dispatch_date && v.estimated_arrival_date && v.estimated_arrival_date < v.dispatch_date) return setLocal("The estimated arrival cannot be before dispatch.");
    const body: Record<string, unknown> = {};
    for (const [key, value] of Object.entries(v)) {
      if (key === "supplier_id" && existing) continue;
      body[key] = value.trim() === "" && !["name", "supplier_id", "destination_warehouse_id", "shipment_type"].includes(key) ? null : value.trim();
    }
    mutation.mutate(body);
  };

  const text = (key: keyof Values, label: string, extra?: { maxLength?: number; required?: boolean; className?: string }) => (
    <LField label={label} required={extra?.required} error={errors[key]?.[0]} className={extra?.className}>
      <Input value={v[key]} maxLength={extra?.maxLength ?? 150} onChange={set(key)} />
    </LField>
  );

  return (
    <div className="space-y-6">
      <Card>
        <CardHeader title="Shipment" />
        <div className="grid gap-4 p-5 sm:grid-cols-2">
          {text("name", "Shipment name", { required: true, maxLength: 200 })}
          <LField label="Supplier" required error={errors.supplier_id?.[0]}>
            {existing ? <Input value={existing.supplier?.name ?? ""} disabled readOnly /> : <SupplierSelect value={v.supplier_id} onChange={(id) => setV((c) => ({ ...c, supplier_id: id }))} />}
          </LField>
          <LField label="Destination warehouse" required error={errors.destination_warehouse_id?.[0]}>
            <Select value={v.destination_warehouse_id} onChange={set("destination_warehouse_id")}>
              <option value="">Select a warehouse</option>
              {warehouses.data?.map((w) => <option key={w.id} value={w.id}>{w.name}</option>)}
            </Select>
          </LField>
          <LField label="Shipment type" required>
            <Select value={v.shipment_type} onChange={set("shipment_type")}>{shipmentTypes.map((t) => <option key={t.value} value={t.value}>{t.label}</option>)}</Select>
          </LField>
        </div>
      </Card>
      <Card>
        <CardHeader title="Route and dates" />
        <div className="grid gap-4 p-5 sm:grid-cols-2 lg:grid-cols-4">
          {text("origin_country", "Origin country (ISO, e.g. JP)", { maxLength: 2 })}
          {text("origin_port", "Origin port")}
          {text("destination_country", "Destination country (ISO)", { maxLength: 2 })}
          {text("destination_port", "Destination port")}
          <LField label="Booking date"><Input type="date" value={v.booking_date} onChange={set("booking_date")} /></LField>
          <LField label="Dispatch date"><Input type="date" value={v.dispatch_date} onChange={set("dispatch_date")} /></LField>
          <LField label="Estimated arrival"><Input type="date" value={v.estimated_arrival_date} onChange={set("estimated_arrival_date")} /></LField>
        </div>
      </Card>
      <Card>
        <CardHeader title="Shipping details" />
        <div className="grid gap-4 p-5 sm:grid-cols-2 lg:grid-cols-3">
          {text("shipping_method", "Shipping method", { maxLength: 100 })}
          {text("freight_forwarder", "Freight forwarder")}
          {text("shipping_agent", "Shipping / clearing agent")}
          {text("tracking_reference", "Tracking reference", { maxLength: 100 })}
          {text("bill_of_lading_number", "Bill of lading no.", { maxLength: 100 })}
          {text("airway_bill_number", "Airway bill no.", { maxLength: 100 })}
          {text("container_number", "Container no.", { maxLength: 100 })}
        </div>
        <div className="grid gap-4 border-t border-border p-5 sm:grid-cols-2">
          <LField label="Notes"><Textarea rows={3} maxLength={5000} value={v.notes} onChange={set("notes")} /></LField>
          <LField label="Internal remarks"><Textarea rows={3} maxLength={5000} value={v.internal_remarks} onChange={set("internal_remarks")} /></LField>
        </div>
      </Card>
      <div className="space-y-3">
        {local && <p className="text-sm text-danger" role="alert">{local}</p>}
        <ErrorSummary errors={errors} />
        <div className="flex gap-2">
          <Button loading={mutation.isPending} onClick={submit}>{existing ? "Save changes" : "Create shipment"}</Button>
          <Button variant="secondary" onClick={() => router.back()}>Cancel</Button>
        </div>
      </div>
    </div>
  );
}

export function ShipmentCreateView() {
  return (
    <RequirePermission anyOf={[Permission.ImportShipmentsCreate]}>
      <PageHeader title="New import shipment" description="Create the shipment, then link purchase orders and add the items being shipped." />
      <Form />
    </RequirePermission>
  );
}

export function ShipmentEditView({ id }: { id: string }) {
  const shipment = useQuery({ queryKey: ["imports", "shipment", id], queryFn: () => api.get<ApiItem<Shipment>>(`/imports/shipments/${id}`).then((r) => r.data) });
  return (
    <RequirePermission anyOf={[Permission.ImportShipmentsUpdate]}>
      <PageHeader title="Edit shipment" description={shipment.data?.number} />
      {shipment.isPending ? <Spinner label="Loading shipment" /> : shipment.error ? <ErrorState error={shipment.error} onRetry={() => shipment.refetch()} /> : <Form existing={shipment.data} />}
    </RequirePermission>
  );
}
