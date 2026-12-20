"use client";

import { useMutation, useQuery } from "@tanstack/react-query";
import { useRouter, useSearchParams } from "next/navigation";
import { useState } from "react";
import { toast } from "sonner";
import { RequirePermission } from "@/components/layout/require-permission";
import { LField } from "@/components/purchasing/purchasing-bits";
import { Button } from "@/components/ui/button";
import { Input, Select } from "@/components/ui/form-controls";
import { Spinner } from "@/components/ui/states";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { api, isApiError, newIdempotencyKey } from "@/lib/api/client";
import type { ApiItem } from "@/lib/api/types";
import type { CustomerReturn, EligibleLine, ReturnInvoiceOption, ReturnReason } from "@/lib/customer-returns-types";
import { Permission } from "@/lib/permissions";
import { errorMessage } from "@/lib/forms";
import { formatQuantity } from "@/lib/money";
import { isDecimal, toUnits } from "@/lib/purchasing";

const today = () => new Date().toISOString().slice(0, 10);

export function useReturnReasons() {
  return useQuery({
    queryKey: ["customer-returns", "reasons"],
    queryFn: () => api.get<{ data: ReturnReason[] }>("/customer-returns/reasons").then((r) => r.data),
    staleTime: 60_000,
  });
}

/** A return is raised against one issued invoice; only what the invoice still allows can be returned. */
export function ReturnCreateView() {
  const router = useRouter();
  const preset = useSearchParams().get("invoice") ?? "";
  const [search, setSearch] = useState("");
  const [invoiceId, setInvoiceId] = useState(preset);
  const [date, setDate] = useState(today());
  const [notes, setNotes] = useState("");
  const [quantities, setQuantities] = useState<Record<string, string>>({});
  const [reasons, setReasons] = useState<Record<string, string>>({});
  const [conditions, setConditions] = useState<Record<string, string>>({});
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [idempotencyKey] = useState(newIdempotencyKey);

  const invoices = useQuery({
    queryKey: ["customer-returns", "invoices", search],
    queryFn: () => api.get<{ invoices: ReturnInvoiceOption[] }>("/customer-returns/invoices", { query: { search } }).then((r) => r.invoices),
  });
  const eligible = useQuery({
    queryKey: ["customer-returns", "eligible", invoiceId],
    queryFn: () => api.get<{ invoice: { id: string; number: string; customer: string }; lines: EligibleLine[] }>("/customer-returns/eligible-lines", { query: { sales_invoice_id: invoiceId } }),
    enabled: invoiceId !== "",
  });
  const reasonList = useReturnReasons();

  const lines = (eligible.data?.lines ?? []).filter((l) => toUnits(l.quantity_returnable) > BigInt(0));
  const chosen = lines.filter((l) => isDecimal(quantities[l.id] ?? "") && toUnits(quantities[l.id] ?? "0") > BigInt(0));
  const over = lines.some((l) => toUnits(quantities[l.id] || "0") > toUnits(l.quantity_returnable));
  const missingReason = chosen.some((l) => !reasons[l.id]);

  const mutation = useMutation({
    mutationFn: () =>
      api.post<ApiItem<CustomerReturn>>(
        "/customer-returns",
        {
          sales_invoice_id: invoiceId,
          return_date: date,
          notes: notes || null,
          lines: chosen.map((l) => ({ invoice_line_id: l.id, quantity: quantities[l.id], reason_id: reasons[l.id], condition_notes: conditions[l.id] || null })),
        },
        { idempotencyKey },
      ),
    onSuccess: (response) => {
      toast.success(response.message ?? "Return created.");
      router.push(`/customer-returns/returns/${response.data.id}`);
    },
    onError: (error) => {
      if (isApiError(error) && error.status === 422) setErrors(error.errors);
      else toast.error(errorMessage(error));
    },
  });

  return (
    <RequirePermission anyOf={[Permission.CustomerReturnsCreate]}>
      <PageHeader title="New customer return" description="Choose the issued invoice the goods were sold on, then the quantities coming back." />
      <div className="space-y-6">
        <Card>
          <CardHeader title="Invoice" />
          <div className="grid gap-4 p-5 sm:grid-cols-2">
            <LField label="Find an issued invoice"><Input placeholder="Invoice number or customer" value={search} onChange={(e) => setSearch(e.target.value)} /></LField>
            <LField label="Invoice" required>
              <Select aria-label="Invoice" value={invoiceId} onChange={(e) => { setInvoiceId(e.target.value); setQuantities({}); }}>
                <option value="">{invoices.isPending ? "Loading invoices…" : "Select an invoice"}</option>
                {invoiceId && !invoices.data?.some((i) => i.id === invoiceId) && eligible.data && <option value={invoiceId}>{eligible.data.invoice.number}</option>}
                {invoices.data?.map((i) => <option key={i.id} value={i.id}>{i.number} · {i.customer} · {i.invoice_date}</option>)}
              </Select>
            </LField>
            <LField label="Return date" required><Input type="date" value={date} onChange={(e) => setDate(e.target.value)} /></LField>
            <LField label="Notes"><Input value={notes} maxLength={2000} onChange={(e) => setNotes(e.target.value)} /></LField>
          </div>
        </Card>
        {invoiceId !== "" && (
          <Card>
            <CardHeader title="Invoice lines" description="Quantities already on another open return are not available." />
            {eligible.isPending ? (
              <Spinner label="Loading invoice lines" />
            ) : lines.length === 0 ? (
              <p className="px-5 py-4 text-sm text-muted">Nothing on this invoice can still be returned.</p>
            ) : (
              <div className="divide-y divide-border">
                {lines.map((l) => (
                  <div key={l.id} className="grid items-end gap-3 p-5 md:grid-cols-12">
                    <p className="text-sm md:col-span-4"><span className="font-mono text-xs">{l.part_number}</span> {l.description}<span className="block text-xs text-muted">Can return {formatQuantity(l.quantity_returnable)} of {formatQuantity(l.quantity_invoiced)}</span></p>
                    <LField label="Quantity" className="md:col-span-2"><Input inputMode="decimal" value={quantities[l.id] ?? ""} onChange={(e) => setQuantities((q) => ({ ...q, [l.id]: e.target.value }))} /></LField>
                    <LField label="Reason" className="md:col-span-3">
                      <Select value={reasons[l.id] ?? ""} onChange={(e) => setReasons((r) => ({ ...r, [l.id]: e.target.value }))}>
                        <option value="">Select a reason</option>
                        {reasonList.data?.filter((r) => r.is_active).map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
                      </Select>
                    </LField>
                    <LField label="Condition notes" className="md:col-span-3"><Input value={conditions[l.id] ?? ""} maxLength={500} onChange={(e) => setConditions((c) => ({ ...c, [l.id]: e.target.value }))} /></LField>
                  </div>
                ))}
              </div>
            )}
          </Card>
        )}
        {Object.keys(errors).length > 0 && (
          <ul className="rounded-control border border-danger/30 bg-danger-soft p-3 text-sm text-danger" role="alert">
            {Object.entries(errors).map(([field, messages]) => <li key={field}>{messages[0]}</li>)}
          </ul>
        )}
        <div className="flex justify-end">
          <Button disabled={chosen.length === 0 || over || missingReason} loading={mutation.isPending} onClick={() => { setErrors({}); mutation.mutate(); }}>Save draft return</Button>
        </div>
      </div>
    </RequirePermission>
  );
}
