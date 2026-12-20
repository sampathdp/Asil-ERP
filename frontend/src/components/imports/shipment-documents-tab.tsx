"use client";

import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Plus, Trash2 } from "lucide-react";
import { useState } from "react";
import { toast } from "sonner";
import { Amount, LField, StatusBadge } from "@/components/imports/imports-bits";
import { DocumentField } from "@/components/master-data/document-field";
import { ReasonDialog } from "@/components/master-data/reason-dialog";
import { Button } from "@/components/ui/button";
import { Select } from "@/components/ui/form-controls";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, CardHeader } from "@/components/ui/surface";
import { API_URL, api } from "@/lib/api/client";
import type { ApiItem, ApiList, FileRecord } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { errorMessage } from "@/lib/forms";
import { documentTypes } from "@/lib/imports";
import type { Attachment, ExchangeRate, Shipment } from "@/lib/imports-types";
import { Permission } from "@/lib/permissions";

const CLOSED = new Set(["closed", "cancelled"]);

/** Purchase orders, supplier invoices and goods receipts tied to the shipment, with their rate snapshots. */
export function PurchaseDocumentsTab({ shipment }: { shipment: Shipment }) {
  const { can } = useAuth();
  const queryClient = useQueryClient();
  const editable = can(Permission.ImportShipmentsUpdate) && !CLOSED.has(shipment.status);
  const [orderId, setOrderId] = useState("");
  const [rateId, setRateId] = useState("");
  const [receiptId, setReceiptId] = useState("");

  const orders = useQuery({
    queryKey: ["purchasing", "orders", "linkable", shipment.supplier?.id],
    queryFn: () => api.get<ApiList<{ id: string; number: string; currency_code: string; status: string }>>("/purchasing/purchase-orders", { query: { per_page: 100, filter: { supplier_id: shipment.supplier?.id } } }).then((r) => r.data),
    enabled: editable && Boolean(shipment.supplier?.id),
  });
  const selected = orders.data?.find((o) => o.id === orderId);
  const rates = useQuery({
    queryKey: ["imports", "rates", "approved", selected?.currency_code],
    queryFn: () => api.get<ApiList<ExchangeRate>>("/imports/exchange-rates", { query: { per_page: 50, sort: "-effective_date", filter: { status: "approved", currency_code: selected?.currency_code } } }).then((r) => r.data),
    enabled: Boolean(selected) && can(Permission.ImportRatesView),
  });
  const receipts = useQuery({
    queryKey: ["purchasing", "receipts", "linkable", shipment.id],
    queryFn: () => api.get<ApiList<{ id: string; number: string; status: string }>>("/purchasing/goods-received-notes", { query: { per_page: 100, sort: "-created_at" } }).then((r) => r.data),
    enabled: editable,
  });

  const refresh = () => void queryClient.invalidateQueries({ queryKey: ["imports"] });
  const link = useMutation({
    mutationFn: ({ path, body }: { path: string; body: unknown }) => api.post<{ message?: string }>(`/imports/shipments/${shipment.id}/${path}`, body),
    onSuccess: (r) => { toast.success(r.message ?? "Linked."); setOrderId(""); setRateId(""); setReceiptId(""); refresh(); },
    onError: (e) => toast.error(errorMessage(e)),
  });
  const unlink = useMutation({
    mutationFn: (path: string) => api.delete<{ message?: string }>(`/imports/shipments/${shipment.id}/${path}`),
    onSuccess: () => { toast.success("Unlinked."); refresh(); },
    onError: (e) => toast.error(errorMessage(e)),
  });

  const foreign = selected !== undefined;

  return (
    <div className="space-y-6">
      <Card>
        <CardHeader title="Purchase orders" description="Foreign-currency orders need an approved exchange-rate snapshot; receipts are valued with it." />
        {(shipment.purchase_orders?.length ?? 0) === 0 ? <p className="px-5 py-4 text-sm text-muted">No purchase order linked yet.</p> : (
          <ul className="divide-y divide-border text-sm">
            {shipment.purchase_orders?.map((o) => (
              <li key={o.id} className="flex items-center justify-between gap-3 px-5 py-2">
                <span><span className="font-mono text-xs">{o.number}</span> · {o.currency_code}{o.exchange_rate && ` @ ${o.exchange_rate}`}</span>
                <span className="flex items-center gap-3">
                  <StatusBadge status={o.status} />
                  {editable && <Button variant="ghost" size="sm" aria-label={`Unlink ${o.number}`} icon={<Trash2 className="size-4" />} onClick={() => unlink.mutate(`purchase-orders/${o.id}`)} />}
                </span>
              </li>
            ))}
          </ul>
        )}
        {editable && (
          <div className="grid gap-3 border-t border-border p-5 md:grid-cols-4">
            <LField label="Link a purchase order">
              <Select value={orderId} onChange={(e) => { setOrderId(e.target.value); setRateId(""); }}>
                <option value="">{orders.isPending ? "Loading…" : "Select an order"}</option>
                {orders.data?.filter((o) => !shipment.purchase_orders?.some((l) => l.id === o.id)).map((o) => <option key={o.id} value={o.id}>{o.number} · {o.currency_code} · {o.status}</option>)}
              </Select>
            </LField>
            {foreign && (
              <LField label={`${selected?.currency_code} rate`} hint="Required for foreign-currency orders. Approved rates only; record one under Exchange rates if none is listed.">
                <Select value={rateId} onChange={(e) => setRateId(e.target.value)}>
                  <option value="">Select a rate</option>
                  {rates.data?.map((r) => <option key={r.id} value={r.id}>{r.rate} · {r.effective_date} · {r.rate_type_label}</option>)}
                </Select>
              </LField>
            )}
            <div className="flex items-end">
              <Button icon={<Plus className="size-4" />} disabled={!orderId} loading={link.isPending} onClick={() => link.mutate({ path: "purchase-orders", body: { purchase_order_id: orderId, exchange_rate_id: rateId || null } })}>Link order</Button>
            </div>
          </div>
        )}
      </Card>

      <Card>
        <CardHeader title="Supplier invoices" description="Invoices linked here keep their own exchange-rate snapshot for variance reporting." />
        {shipment.financials_visible === false ? <p className="px-5 py-4 text-sm text-muted">Invoice figures need permission to view import financials.</p> : (shipment.invoices?.length ?? 0) === 0 ? <p className="px-5 py-4 text-sm text-muted">No invoice linked.</p> : (
          <ul className="divide-y divide-border text-sm">
            {shipment.invoices?.map((i) => (
              <li key={i.id} className="flex items-center justify-between gap-3 px-5 py-2">
                <span><span className="font-mono text-xs">{i.internal_reference}</span> · {i.invoice_number}</span>
                <span className="flex items-center gap-3 tabular-nums">{i.total} {i.currency_code}{i.exchange_rate && ` @ ${i.exchange_rate}`} = <Amount value={i.total_base} />
                  {editable && <Button variant="ghost" size="sm" aria-label={`Unlink ${i.invoice_number}`} icon={<Trash2 className="size-4" />} onClick={() => unlink.mutate(`invoices/${i.id}`)} />}
                </span>
              </li>
            ))}
          </ul>
        )}
      </Card>

      <Card>
        <CardHeader title="Goods received notes" description="Link each receipt before it is posted so its stock is valued with this shipment's rate." />
        {(shipment.receipts?.length ?? 0) === 0 ? <p className="px-5 py-4 text-sm text-muted">No receipt linked.</p> : (
          <ul className="divide-y divide-border text-sm">
            {shipment.receipts?.map((r) => (
              <li key={r.id} className="flex items-center justify-between gap-3 px-5 py-2">
                <span><span className="font-mono text-xs">{r.number}</span> · {r.purchase_order} · {r.received_date}</span>
                <span className="flex items-center gap-3"><StatusBadge status={r.status} />
                  {editable && r.status !== "posted" && <Button variant="ghost" size="sm" aria-label={`Unlink ${r.number}`} icon={<Trash2 className="size-4" />} onClick={() => unlink.mutate(`receipts/${r.id}`)} />}
                </span>
              </li>
            ))}
          </ul>
        )}
        {editable && (
          <div className="grid gap-3 border-t border-border p-5 md:grid-cols-4">
            <LField label="Link a receipt">
              <Select value={receiptId} onChange={(e) => setReceiptId(e.target.value)}>
                <option value="">{receipts.isPending ? "Loading…" : "Select a receipt"}</option>
                {receipts.data?.filter((r) => !["posted", "cancelled", "reversed"].includes(r.status) && !shipment.receipts?.some((l) => l.id === r.id)).map((r) => <option key={r.id} value={r.id}>{r.number} · {r.status}</option>)}
              </Select>
            </LField>
            <div className="flex items-end"><Button icon={<Plus className="size-4" />} disabled={!receiptId} loading={link.isPending} onClick={() => link.mutate({ path: "receipts", body: { goods_received_note_id: receiptId } })}>Link receipt</Button></div>
          </div>
        )}
      </Card>
    </div>
  );
}

/** Customs, shipping and supplier documents kept with the shipment (private storage, audited downloads). */
export function DocumentsTab({ shipment }: { shipment: Shipment }) {
  const { can } = useAuth();
  const queryClient = useQueryClient();
  const editable = can(Permission.ImportShipmentsManageDocuments) && !CLOSED.has(shipment.status);
  const [type, setType] = useState("commercial_invoice");
  const [file, setFile] = useState<FileRecord | null>(null);
  const [removing, setRemoving] = useState<Attachment | null>(null);

  const docs = useQuery({
    queryKey: ["imports", "documents", shipment.id],
    queryFn: () => api.get<ApiList<Attachment>>(`/imports/shipments/${shipment.id}/documents`).then((r) => r.data),
  });
  const refresh = () => void queryClient.invalidateQueries({ queryKey: ["imports", "documents", shipment.id] });

  const attach = useMutation({
    mutationFn: () => api.post<ApiItem<Attachment>>(`/imports/shipments/${shipment.id}/documents`, { file_id: file?.id, document_type: type }),
    onSuccess: () => { toast.success("Document attached."); setFile(null); refresh(); },
    onError: (e) => toast.error(errorMessage(e)),
  });
  const remove = useMutation({
    mutationFn: ({ doc, reason }: { doc: Attachment; reason: string }) => api.post<{ message?: string }>(`/imports/shipments/${shipment.id}/documents/${doc.id}/remove`, { reason }),
    onSuccess: () => { toast.success("Document removed from the shipment."); setRemoving(null); refresh(); },
    onError: (e) => { setRemoving(null); toast.error(errorMessage(e)); },
  });

  return (
    <Card>
      <CardHeader title="Documents" description="PDF, JPG, PNG or WEBP. Removed documents stay in the audit history." />
      {docs.isPending ? <Spinner label="Loading documents" /> : docs.error ? <ErrorState error={docs.error} onRetry={() => docs.refetch()} /> : docs.data.length === 0 ? (
        <p className="px-5 py-4 text-sm text-muted">No documents attached.</p>
      ) : (
        <ul className="divide-y divide-border text-sm">
          {docs.data.map((d) => (
            <li key={d.id} className="flex items-center justify-between gap-3 px-5 py-2">
              <span className={d.removed_at ? "text-muted line-through" : undefined}>
                {d.removed_at ? d.file_name : <a className="text-primary hover:underline" target="_blank" rel="noopener noreferrer" href={`${API_URL}/api/v1/imports/shipments/${shipment.id}/documents/${d.id}/download`}>{d.file_name}</a>}
                <span className="ml-2 text-muted">{d.document_type_label}</span>
              </span>
              {editable && !d.removed_at && <Button variant="ghost" size="sm" aria-label={`Remove ${d.file_name}`} icon={<Trash2 className="size-4" />} onClick={() => setRemoving(d)} />}
            </li>
          ))}
        </ul>
      )}
      {editable && (
        <div className="grid gap-3 border-t border-border p-5 md:grid-cols-3">
          <LField label="Document type"><Select value={type} onChange={(e) => setType(e.target.value)}>{documentTypes.map((t) => <option key={t.value} value={t.value}>{t.label}</option>)}</Select></LField>
          <DocumentField label="File" category="import_document" value={file} onChange={setFile} />
          <div className="flex items-end"><Button disabled={!file} loading={attach.isPending} onClick={() => attach.mutate()}>Attach</Button></div>
        </div>
      )}
      {removing && <ReasonDialog title={`Remove ${removing.file_name}`} confirmLabel="Remove" loading={remove.isPending} onConfirm={(reason) => remove.mutate({ doc: removing, reason })} onClose={() => setRemoving(null)} />}
    </Card>
  );
}
