"use client";

import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Plus } from "lucide-react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { useState } from "react";
import { toast } from "sonner";
import { Amount, ErrorSummary, LField, StatusBadge } from "@/components/imports/imports-bits";
import { RequirePermission } from "@/components/layout/require-permission";
import { ReasonDialog } from "@/components/master-data/reason-dialog";
import { Button } from "@/components/ui/button";
import { Checkbox, Input, Select, Textarea } from "@/components/ui/form-controls";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { api, isApiError } from "@/lib/api/client";
import type { ApiItem, ApiList } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { errorMessage } from "@/lib/forms";
import { allocationMethods, capitalizationClasses, humanize } from "@/lib/imports";
import type { CostCategory, ExchangeRate, Shipment, ShipmentCost } from "@/lib/imports-types";
import { Permission } from "@/lib/permissions";
import { isDecimal } from "@/lib/purchasing";

const today = () => new Date().toISOString().slice(0, 10);
const CLOSED = new Set(["closed", "cancelled"]);

export function useShipment(id: string) {
  return useQuery({ queryKey: ["imports", "shipment", id], queryFn: () => api.get<ApiItem<Shipment>>(`/imports/shipments/${id}`).then((r) => r.data) });
}

/** Charges of one shipment. `group` narrows the table to one cost group (for example customs). */
export function CostsTable({ shipment, group }: { shipment: Shipment; group?: string }) {
  const { can } = useAuth();
  const queryClient = useQueryClient();
  const [cancelling, setCancelling] = useState<ShipmentCost | null>(null);

  const costs = useQuery({
    queryKey: ["imports", "costs", shipment.id],
    queryFn: () => api.get<ApiList<ShipmentCost>>(`/imports/shipments/${shipment.id}/costs`).then((r) => r.data),
    enabled: can(Permission.ImportCostsView),
  });
  const refresh = () => void queryClient.invalidateQueries({ queryKey: ["imports"] });
  const review = useMutation({
    mutationFn: (cost: ShipmentCost) => api.post<{ message?: string }>(`/imports/shipments/${shipment.id}/costs/${cost.id}/review`, {}),
    onSuccess: () => { toast.success("Treatment confirmed."); refresh(); },
    onError: (e) => toast.error(errorMessage(e)),
  });
  const cancel = useMutation({
    mutationFn: ({ cost, reason }: { cost: ShipmentCost; reason: string }) => api.post<{ message?: string }>(`/imports/shipments/${shipment.id}/costs/${cost.id}/cancel`, { reason }),
    onSuccess: () => { toast.success("Charge cancelled."); setCancelling(null); refresh(); },
    onError: (e) => { setCancelling(null); toast.error(errorMessage(e)); },
  });

  if (!can(Permission.ImportCostsView)) return <p className="px-5 py-4 text-sm text-muted">You do not have permission to view import charges.</p>;
  if (costs.isPending) return <Spinner label="Loading charges" />;
  if (costs.error) return <ErrorState error={costs.error} onRetry={() => costs.refetch()} />;
  const rows = costs.data.filter((c) => !group || c.category?.cost_group === group);
  if (rows.length === 0) return <p className="px-5 py-4 text-sm text-muted">No charges recorded{group ? ` in ${humanize(group)}` : ""}.</p>;
  const open = !CLOSED.has(shipment.status);

  return (
    <>
      <div className="overflow-x-auto">
        <table className="w-full text-sm">
          <thead className="border-b border-border text-left text-xs uppercase text-muted">
            <tr><th className="px-4 py-2">Date</th><th className="px-4 py-2">Charge</th><th className="px-4 py-2">Treatment</th><th className="px-4 py-2">Allocation</th><th className="px-4 py-2 text-right">Amount</th><th className="px-4 py-2 text-right">Base amount</th><th className="px-4 py-2">Status</th><th /></tr>
          </thead>
          <tbody className="divide-y divide-border">
            {rows.map((c) => (
              <tr key={c.id} className={c.status === "cancelled" ? "text-muted line-through" : undefined}>
                <td className="px-4 py-2">{c.cost_date}</td>
                <td className="px-4 py-2">{c.category?.name} <span className="text-muted">· {c.description}</span>
                  {c.is_estimate && <span className="ml-2 rounded bg-warning-soft px-1.5 py-0.5 text-xs text-warning" title="An estimate, not an official assessment">Estimate</span>}
                </td>
                <td className="px-4 py-2">{c.capitalization_class_label}{!c.classification_reviewed && c.status !== "cancelled" && <span className="ml-2 text-xs text-warning">needs review</span>}</td>
                <td className="px-4 py-2">{humanize(c.allocation_method)}</td>
                <td className="px-4 py-2 text-right tabular-nums">{c.amount} {c.currency_code}</td>
                <td className="px-4 py-2 text-right"><Amount value={c.base_amount} /></td>
                <td className="px-4 py-2"><StatusBadge status={c.status} />{c.calculation && <span className="ml-1 text-xs text-muted">{c.calculation.number}</span>}</td>
                <td className="px-4 py-2 text-right">
                  <span className="flex justify-end gap-1">
                    {c.status === "active" && !c.classification_reviewed && can(Permission.ImportCostsReview) && <Button size="sm" variant="secondary" loading={review.isPending && review.variables?.id === c.id} onClick={() => review.mutate(c)}>Confirm treatment</Button>}
                    {c.status === "active" && open && !c.calculation && can(Permission.ImportCostsManage) && <Button size="sm" variant="ghost" onClick={() => setCancelling(c)}>Cancel</Button>}
                  </span>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      {cancelling && <ReasonDialog title={`Cancel charge: ${cancelling.description}`} confirmLabel="Cancel charge" loading={cancel.isPending} onConfirm={(reason) => cancel.mutate({ cost: cancelling, reason })} onClose={() => setCancelling(null)} />}
    </>
  );
}

export function ShipmentCostsView({ id }: { id: string }) {
  const { can } = useAuth();
  const shipment = useShipment(id);
  return (
    <RequirePermission anyOf={[Permission.ImportCostsView]}>
      {shipment.isPending ? <Spinner label="Loading shipment" /> : shipment.error ? <ErrorState error={shipment.error} onRetry={() => shipment.refetch()} /> : (
        <>
          <PageHeader
            title={`Charges · ${shipment.data.number}`}
            description="Freight, customs, insurance and other charges. Estimates are shown as estimates, never as official assessments."
            actions={can(Permission.ImportCostsManage) && !CLOSED.has(shipment.data.status) && <Link href={`/imports/shipments/${id}/costs/create`}><Button icon={<Plus className="size-4" />}>Add charge</Button></Link>}
          />
          <Card><CostsTable shipment={shipment.data} /></Card>
        </>
      )}
    </RequirePermission>
  );
}

function CostForm({ shipment }: { shipment: Shipment }) {
  const router = useRouter();
  const [categoryId, setCategoryId] = useState("");
  const [description, setDescription] = useState("");
  const [vendor, setVendor] = useState("");
  const [invoiceRef, setInvoiceRef] = useState("");
  const [date, setDate] = useState(today());
  const [amount, setAmount] = useState("");
  const [currency, setCurrency] = useState("");
  const [rateId, setRateId] = useState("");
  const [klass, setKlass] = useState("");
  const [method, setMethod] = useState("");
  const [estimate, setEstimate] = useState(false);
  const [assessment, setAssessment] = useState("");
  const [notes, setNotes] = useState("");
  const [manual, setManual] = useState<Record<string, string>>({});
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [local, setLocal] = useState<string | undefined>();

  const categories = useQuery({
    queryKey: ["imports", "categories"],
    queryFn: () => api.get<ApiList<CostCategory>>("/imports/cost-categories").then((r) => r.data.filter((c) => c.is_active)),
  });
  const category = categories.data?.find((c) => c.id === categoryId);
  const rates = useQuery({
    queryKey: ["imports", "rates", "approved", currency.toUpperCase()],
    queryFn: () => api.get<ApiList<ExchangeRate>>("/imports/exchange-rates", { query: { per_page: 50, sort: "-effective_date", filter: { status: "approved", currency_code: currency.toUpperCase() } } }).then((r) => r.data),
    enabled: currency.length === 3,
  });
  const effectiveMethod = method || category?.default_allocation_method || "value";

  const mutation = useMutation({
    mutationFn: (body: unknown) => api.post<ApiItem<ShipmentCost>>(`/imports/shipments/${shipment.id}/costs`, body),
    onSuccess: (response) => {
      toast.success(response.message ?? "Charge recorded.");
      router.push(`/imports/shipments/${shipment.id}/costs`);
    },
    onError: (error) => {
      if (isApiError(error) && error.status === 422) setErrors(error.errors);
      else toast.error(errorMessage(error));
    },
  });

  const submit = () => {
    setErrors({});
    setLocal(undefined);
    if (!categoryId) return setLocal("Select a charge category.");
    if (description.trim() === "") return setLocal("Describe the charge.");
    if (!isDecimal(amount) || Number(amount) <= 0) return setLocal("Enter an amount greater than zero (up to 4 decimals).");
    if (!/^[A-Za-z]{3}$/.test(currency)) return setLocal("Enter the currency of the charge, for example LKR or USD.");
    const body: Record<string, unknown> = {
      category_id: categoryId, description: description.trim(), vendor_name: vendor.trim() || null, invoice_reference: invoiceRef.trim() || null,
      cost_date: date, amount, currency_code: currency.toUpperCase(), exchange_rate_id: rateId || null,
      capitalization_class: klass || null, allocation_method: method || null, is_estimate: estimate, assessment_reference: assessment.trim() || null, notes: notes.trim() || null,
    };
    if (effectiveMethod === "manual") {
      const entries = Object.fromEntries((shipment.items ?? []).map((i) => [i.id, manual[i.id] || "0"]));
      if (!Object.values(entries).every((v) => isDecimal(v))) return setLocal("Manual shares must be numbers.");
      body.manual_allocations = entries;
    }
    mutation.mutate(body);
  };

  return (
    <div className="space-y-6">
      <Card>
        <CardHeader title="Charge" description="The category sets the default treatment and allocation method. Change them here if this charge differs; a second person confirms the treatment." />
        <div className="grid gap-4 p-5 sm:grid-cols-2 lg:grid-cols-3">
          <LField label="Category" required error={errors.category_id?.[0]}>
            <Select value={categoryId} onChange={(e) => setCategoryId(e.target.value)}>
              <option value="">{categories.isPending ? "Loading…" : "Select a category"}</option>
              {categories.data?.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            </Select>
          </LField>
          <LField label="Description" required className="lg:col-span-2" error={errors.description?.[0]}><Input value={description} maxLength={255} onChange={(e) => setDescription(e.target.value)} /></LField>
          <LField label="Charge date" required><Input type="date" value={date} onChange={(e) => setDate(e.target.value)} /></LField>
          <LField label="Amount" required error={errors.amount?.[0]}><Input inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} /></LField>
          <LField label="Currency" required hint="The currency the charge was billed in."><Input value={currency} maxLength={3} placeholder="LKR" onChange={(e) => setCurrency(e.target.value)} /></LField>
          {currency.length === 3 && (
            <LField label="Exchange rate" hint="Needed when the charge is not in the base currency. Approved rates only.">
              <Select value={rateId} onChange={(e) => setRateId(e.target.value)}>
                <option value="">None (base currency)</option>
                {rates.data?.map((r) => <option key={r.id} value={r.id}>{r.rate} · {r.effective_date} · {r.rate_type_label}</option>)}
              </Select>
            </LField>
          )}
          <LField label="Vendor / agent"><Input value={vendor} maxLength={150} onChange={(e) => setVendor(e.target.value)} /></LField>
          <LField label="Invoice reference"><Input value={invoiceRef} maxLength={100} onChange={(e) => setInvoiceRef(e.target.value)} /></LField>
        </div>
      </Card>
      <Card>
        <CardHeader title="Treatment and allocation" />
        <div className="grid gap-4 p-5 sm:grid-cols-2">
          <LField label="Treatment" hint="Only charges treated as inventory cost change product cost.">
            <Select value={klass} onChange={(e) => setKlass(e.target.value)}>
              <option value="">{category ? `Category default: ${category.capitalization_class_label}` : "Category default"}</option>
              {capitalizationClasses.map((c) => <option key={c.value} value={c.value}>{c.label}</option>)}
            </Select>
          </LField>
          <LField label="Allocation method">
            <Select value={method} onChange={(e) => setMethod(e.target.value)}>
              <option value="">{category ? `Category default: ${humanize(category.default_allocation_method)}` : "Category default"}</option>
              {allocationMethods.map((m) => <option key={m.value} value={m.value}>{m.label}</option>)}
            </Select>
          </LField>
          <label className="flex items-center gap-2 text-sm"><Checkbox checked={estimate} onChange={(e) => setEstimate(e.target.checked)} /> This is an estimate, not an official assessment</label>
          <LField label="Assessment reference (customs)"><Input value={assessment} maxLength={150} onChange={(e) => setAssessment(e.target.value)} /></LField>
        </div>
        {effectiveMethod === "manual" && (
          <div className="space-y-2 border-t border-border p-5">
            <p className="text-sm font-medium text-ink-soft">Manual shares (base currency; they must add up to the charge)</p>
            {(shipment.items ?? []).map((i) => (
              <div key={i.id} className="grid items-center gap-3 sm:grid-cols-3">
                <span className="text-sm"><span className="font-mono text-xs">{i.part_number}</span> {i.description}</span>
                <Input aria-label={`Share for ${i.part_number}`} inputMode="decimal" value={manual[i.id] ?? ""} onChange={(e) => setManual((c) => ({ ...c, [i.id]: e.target.value }))} />
              </div>
            ))}
          </div>
        )}
        <div className="border-t border-border p-5"><LField label="Notes"><Textarea rows={2} maxLength={5000} value={notes} onChange={(e) => setNotes(e.target.value)} /></LField></div>
      </Card>
      <div className="space-y-3">
        {local && <p className="text-sm text-danger" role="alert">{local}</p>}
        <ErrorSummary errors={errors} />
        <div className="flex gap-2">
          <Button loading={mutation.isPending} onClick={submit}>Record charge</Button>
          <Button variant="secondary" onClick={() => router.back()}>Cancel</Button>
        </div>
      </div>
    </div>
  );
}

export function ShipmentCostCreateView({ id }: { id: string }) {
  const shipment = useShipment(id);
  return (
    <RequirePermission anyOf={[Permission.ImportCostsManage]}>
      {shipment.isPending ? <Spinner label="Loading shipment" /> : shipment.error ? <ErrorState error={shipment.error} onRetry={() => shipment.refetch()} /> : (
        <>
          <PageHeader title={`Add charge · ${shipment.data.number}`} description={shipment.data.name} />
          <CostForm shipment={shipment.data} />
        </>
      )}
    </RequirePermission>
  );
}
