"use client";

import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Pencil } from "lucide-react";
import Link from "next/link";
import { useState } from "react";
import { toast } from "sonner";
import { Amount, StatusBadge } from "@/components/imports/imports-bits";
import { DocumentsTab, PurchaseDocumentsTab } from "@/components/imports/shipment-documents-tab";
import { ShipmentProductsTab } from "@/components/imports/shipment-products-tab";
import { CostsTable, useShipment } from "@/components/imports/shipment-costs";
import { RequirePermission } from "@/components/layout/require-permission";
import { DetailList, orDash } from "@/components/master-data/detail-list";
import { ReasonDialog } from "@/components/master-data/reason-dialog";
import { RecordHistory } from "@/components/master-data/record-history";
import { Button } from "@/components/ui/button";
import { Input, Select } from "@/components/ui/form-controls";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiList } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { errorMessage } from "@/lib/forms";
import { humanize, nextStatuses, reasonStatuses } from "@/lib/imports";
import type { Shipment, ShipmentHistoryEntry } from "@/lib/imports-types";
import { Permission } from "@/lib/permissions";
import { cn } from "@/lib/utils";

const TABS = [
  { key: "overview", label: "Overview" },
  { key: "products", label: "Products" },
  { key: "documents", label: "Purchase documents" },
  { key: "shipping", label: "Shipping info" },
  { key: "customs", label: "Customs" },
  { key: "expenses", label: "Import expenses" },
  { key: "landed", label: "Landed cost" },
  { key: "files", label: "Documents" },
  { key: "timeline", label: "Timeline" },
  { key: "audit", label: "Audit history" },
] as const;
type TabKey = (typeof TABS)[number]["key"];

function Timeline({ id }: { id: string }) {
  const history = useQuery({
    queryKey: ["imports", "history", id],
    queryFn: () => api.get<ApiList<ShipmentHistoryEntry>>(`/imports/shipments/${id}/history`).then((r) => r.data),
  });
  return (
    <Card>
      <CardHeader title="Status timeline" description="Every status change with who made it and why." />
      {history.isPending ? <Spinner label="Loading timeline" /> : history.error ? <ErrorState error={history.error} onRetry={() => history.refetch()} /> : history.data.length === 0 ? (
        <p className="px-5 py-4 text-sm text-muted">No history yet.</p>
      ) : (
        <ol className="divide-y divide-border text-sm">
          {history.data.map((h) => (
            <li key={h.id} className="px-5 py-2">
              <span className="font-medium">{humanize(h.action)}</span>
              {h.to_status && <span> → {humanize(h.to_status)}</span>} by {h.actor?.name ?? "system"} · {new Date(h.created_at).toLocaleString()}
              {h.reason && <span className="text-muted"> — {h.reason}</span>}
            </li>
          ))}
        </ol>
      )}
    </Card>
  );
}

/** Submit, approve, reject and move-to-next-stage buttons. The API checks permission, state and maker-checker again. */
function ShipmentActions({ shipment }: { shipment: Shipment }) {
  const { can } = useAuth();
  const queryClient = useQueryClient();
  const [rejecting, setRejecting] = useState(false);
  const [target, setTarget] = useState("");
  const [date, setDate] = useState("");
  const [reasonFor, setReasonFor] = useState<string | null>(null);

  const refresh = () => void queryClient.invalidateQueries({ queryKey: ["imports"] });
  const post = useMutation({
    mutationFn: ({ path, body }: { path: string; body?: unknown }) => api.post<{ message?: string }>(`/imports/shipments/${shipment.id}/${path}`, body),
    onSuccess: (r) => { toast.success(r.message ?? "Saved."); setRejecting(false); setReasonFor(null); setTarget(""); setDate(""); refresh(); },
    onError: (e) => { setRejecting(false); setReasonFor(null); toast.error(errorMessage(e)); },
  });

  const next = can(Permission.ImportShipmentsManageStatus) ? nextStatuses(shipment.status) : [];
  const move = (status: string, reason?: string) => post.mutate({ path: "transition", body: { status, reason, date: date || undefined } });

  return (
    <>
      {shipment.status === "draft" && can(Permission.ImportShipmentsSubmit) && <Button loading={post.isPending} onClick={() => post.mutate({ path: "submit" })}>Submit for approval</Button>}
      {shipment.status === "pending_approval" && can(Permission.ImportShipmentsApprove) && (
        <>
          <Button loading={post.isPending} onClick={() => post.mutate({ path: "approve" })}>Approve</Button>
          <Button variant="secondary" onClick={() => setRejecting(true)}>Reject</Button>
        </>
      )}
      {next.length > 0 && (
        <span className="flex items-center gap-2">
          <Select aria-label="Move shipment to" className="w-48" value={target} onChange={(e) => setTarget(e.target.value)}>
            <option value="">Move to…</option>
            {next.map((s) => <option key={s.value} value={s.value}>{s.label}</option>)}
          </Select>
          <Input aria-label="Date of change" type="date" className="w-40" value={date} onChange={(e) => setDate(e.target.value)} />
          <Button disabled={!target} loading={post.isPending} onClick={() => (reasonStatuses.has(target) ? setReasonFor(target) : move(target))}>Update</Button>
        </span>
      )}
      {rejecting && <ReasonDialog title={`Reject ${shipment.number}`} confirmLabel="Reject" loading={post.isPending} onConfirm={(reason) => post.mutate({ path: "reject", body: { reason } })} onClose={() => setRejecting(false)} />}
      {reasonFor && <ReasonDialog title={`${humanize(reasonFor)}: ${shipment.number}`} confirmLabel={humanize(reasonFor)} loading={post.isPending} onConfirm={(reason) => move(reasonFor, reason)} onClose={() => setReasonFor(null)} />}
    </>
  );
}

export function ShipmentDetailView({ id }: { id: string }) {
  const { can } = useAuth();
  const shipment = useShipment(id);
  const [tab, setTab] = useState<TabKey>("overview");
  const s = shipment.data;

  return (
    <RequirePermission anyOf={[Permission.ImportShipmentsView]}>
      {shipment.isPending ? (
        <Spinner label="Loading shipment" />
      ) : shipment.error || !s ? (
        <ErrorState error={shipment.error} onRetry={() => shipment.refetch()} />
      ) : (
        <>
          <PageHeader
            title={`${s.number} · ${s.name}`}
            description={`${s.supplier?.name ?? ""} → ${s.warehouse?.name ?? ""}`}
            actions={
              <>
                {["draft", "approved", "booked"].includes(s.status) && can(Permission.ImportShipmentsUpdate) && (
                  <Link href={`/imports/shipments/${s.id}/edit`}><Button variant="secondary" icon={<Pencil className="size-4" />}>Edit</Button></Link>
                )}
                <ShipmentActions shipment={s} />
              </>
            }
          />
          <div role="tablist" aria-label="Shipment sections" className="mb-4 flex flex-wrap gap-1 border-b border-border">
            {TABS.map((t) => (
              <button
                key={t.key}
                role="tab"
                type="button"
                aria-selected={tab === t.key}
                onClick={() => setTab(t.key)}
                className={cn("-mb-px border-b-2 px-3 py-2 text-sm font-medium", tab === t.key ? "border-primary text-primary" : "border-transparent text-muted hover:text-ink")}
              >
                {t.label}
              </button>
            ))}
          </div>

          {tab === "overview" && (
            <div className="space-y-6">
              <Card>
                <CardHeader title="Summary" actions={<StatusBadge status={s.status} label={s.status_label} />} />
                <div className="p-5">
                  <DetailList items={[
                    { label: "Supplier", value: s.supplier?.name ?? "—" },
                    { label: "Destination", value: s.warehouse?.name ?? "—" },
                    { label: "Type", value: s.shipment_type_label },
                    { label: "Route", value: `${orDash(s.origin_port)} (${orDash(s.origin_country)}) → ${orDash(s.destination_port)} (${orDash(s.destination_country)})` },
                    { label: "Estimated arrival", value: orDash(s.estimated_arrival_date) },
                    { label: "Actual arrival", value: orDash(s.actual_arrival_date) },
                    { label: "Customs cleared", value: orDash(s.customs_clearance_date) },
                    { label: "Items", value: s.items?.length ?? s.item_count ?? 0 },
                    { label: "Created by", value: s.created_by?.name ?? "—" },
                    { label: "Approved by", value: s.approved_by?.name ?? "—" },
                  ]} />
                </div>
                {s.status_reason && <p className="border-t border-border px-5 py-3 text-sm text-muted">Reason: {s.status_reason}</p>}
              </Card>
              {s.invoices && s.invoices.length > 0 && (
                <Card>
                  <CardHeader title="Supplier invoice value" description="In base currency, at each invoice's exchange-rate snapshot." />
                  <ul className="divide-y divide-border text-sm">
                    {s.invoices.map((i) => <li key={i.id} className="flex items-center justify-between px-5 py-2"><span>{i.invoice_number}</span><Amount value={i.total_base} /></li>)}
                  </ul>
                </Card>
              )}
            </div>
          )}
          {tab === "products" && <ShipmentProductsTab shipment={s} />}
          {tab === "documents" && <PurchaseDocumentsTab shipment={s} />}
          {tab === "shipping" && (
            <Card>
              <CardHeader title="Shipping information" />
              <div className="p-5">
                <DetailList items={[
                  { label: "Shipping method", value: orDash(s.shipping_method) },
                  { label: "Freight forwarder", value: orDash(s.freight_forwarder) },
                  { label: "Shipping / clearing agent", value: orDash(s.shipping_agent) },
                  { label: "Tracking reference", value: orDash(s.tracking_reference) },
                  { label: "Bill of lading", value: orDash(s.bill_of_lading_number) },
                  { label: "Airway bill", value: orDash(s.airway_bill_number) },
                  { label: "Container", value: orDash(s.container_number) },
                  { label: "Booking date", value: orDash(s.booking_date) },
                  { label: "Dispatch date", value: orDash(s.dispatch_date) },
                  { label: "Notes", value: orDash(s.notes) },
                  { label: "Internal remarks", value: orDash(s.internal_remarks) },
                ]} />
              </div>
            </Card>
          )}
          {tab === "customs" && (
            <Card>
              <CardHeader title="Customs" description="Charges entered from the customs assessment. Rates are never assumed: enter what customs assessed or mark it as an estimate." actions={can(Permission.ImportCostsManage) && <Link href={`/imports/shipments/${s.id}/costs/create`}><Button variant="secondary">Add charge</Button></Link>} />
              <div className="border-b border-border p-5 text-sm"><span className="text-muted">Clearance date:</span> {orDash(s.customs_clearance_date)}</div>
              <CostsTable shipment={s} group="customs" />
            </Card>
          )}
          {tab === "expenses" && (
            <Card>
              <CardHeader title="Import expenses" description="All charges on this shipment." actions={can(Permission.ImportCostsManage) && <Link href={`/imports/shipments/${s.id}/costs/create`}><Button variant="secondary">Add charge</Button></Link>} />
              <CostsTable shipment={s} />
            </Card>
          )}
          {tab === "landed" && (
            <Card className="p-5 text-sm">
              <p className="text-ink-soft">Prepare, review, approve and post the landed-cost calculation for this shipment.</p>
              <div className="mt-3 flex gap-3">
                {can(Permission.LandedCostsView) ? (
                  <>
                    <Link href={`/imports/shipments/${s.id}/landed-cost`}><Button>Open landed cost</Button></Link>
                    <Link href={`/imports/shipments/${s.id}/landed-cost/review`}><Button variant="secondary">Detailed review</Button></Link>
                  </>
                ) : <span className="text-muted">You do not have permission to view landed cost.</span>}
              </div>
            </Card>
          )}
          {tab === "files" && <DocumentsTab shipment={s} />}
          {tab === "timeline" && <Timeline id={s.id} />}
          {tab === "audit" && <RecordHistory path={`/imports/shipments/${s.id}/audit`} queryKey={["imports", "audit", s.id]} />}
        </>
      )}
    </RequirePermission>
  );
}

