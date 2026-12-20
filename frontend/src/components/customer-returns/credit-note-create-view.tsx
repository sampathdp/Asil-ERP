"use client";

import { useMutation, useQuery } from "@tanstack/react-query";
import { useRouter, useSearchParams } from "next/navigation";
import { useState } from "react";
import { toast } from "sonner";
import { RequirePermission } from "@/components/layout/require-permission";
import { LField } from "@/components/purchasing/purchasing-bits";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/form-controls";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { api, isApiError, newIdempotencyKey } from "@/lib/api/client";
import type { ApiItem } from "@/lib/api/types";
import type { CustomerCreditNote, CustomerReturn } from "@/lib/customer-returns-types";
import { errorMessage } from "@/lib/forms";
import { formatQuantity } from "@/lib/money";
import { Permission } from "@/lib/permissions";
import { fromUnits, isDecimal, toUnits } from "@/lib/purchasing";

const today = () => new Date().toISOString().slice(0, 10);

/** Credit is raised for goods that were received, accepted and posted, never more than once. Price comes from the invoice. */
export function CreditNoteCreateView() {
  const router = useRouter();
  const returnId = useSearchParams().get("return") ?? "";
  const [date, setDate] = useState(today());
  const [notes, setNotes] = useState("");
  const [quantities, setQuantities] = useState<Record<string, string>>({});
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [idempotencyKey] = useState(newIdempotencyKey);

  const ret = useQuery({
    queryKey: ["customer-returns", "returns", "detail", returnId],
    queryFn: () => api.get<ApiItem<CustomerReturn>>(`/customer-returns/${returnId}`).then((r) => r.data),
    enabled: returnId !== "",
  });

  const lines = (ret.data?.lines ?? []).map((l) => ({ line: l, left: toUnits(l.quantity_received) - toUnits(l.quantity_rejected) - toUnits(l.quantity_credited) })).filter((r) => r.left > BigInt(0));
  const chosen = lines.filter((r) => isDecimal(quantities[r.line.id] ?? "") && toUnits(quantities[r.line.id] ?? "0") > BigInt(0));
  const over = lines.some((r) => toUnits(quantities[r.line.id] || "0") > r.left);

  const mutation = useMutation({
    mutationFn: () =>
      api.post<ApiItem<CustomerCreditNote>>(
        "/customer-returns/credit-notes",
        { customer_return_id: returnId, credit_date: date, notes: notes || null, lines: chosen.map((r) => ({ return_line_id: r.line.id, quantity: quantities[r.line.id] })) },
        { idempotencyKey },
      ),
    onSuccess: (response) => {
      toast.success(response.message ?? "Credit note created.");
      router.push(`/customer-returns/credit-notes/${response.data.id}`);
    },
    onError: (error) => {
      if (isApiError(error) && error.status === 422) setErrors(error.errors);
      else toast.error(errorMessage(error));
    },
  });

  return (
    <RequirePermission anyOf={[Permission.CustomerCreditNotesCreate]}>
      <PageHeader title="New credit note" description="Credit accepted goods from a completed return. Nothing is refunded or settled here; receivables arrive in Stage 2.8." />
      {returnId === "" ? (
        <Card className="p-5 text-sm text-muted">Open a completed return and choose Create credit note.</Card>
      ) : ret.isPending ? (
        <Spinner label="Loading return" />
      ) : ret.error ? (
        <ErrorState error={ret.error} onRetry={() => ret.refetch()} />
      ) : (
        <div className="space-y-6">
          <Card>
            <CardHeader title={`Return ${ret.data.number}`} description={ret.data.customer.name} />
            <div className="grid gap-4 p-5 sm:grid-cols-2">
              <LField label="Credit date" required><Input type="date" value={date} onChange={(e) => setDate(e.target.value)} /></LField>
              <LField label="Notes"><Input value={notes} maxLength={2000} onChange={(e) => setNotes(e.target.value)} /></LField>
            </div>
          </Card>
          <Card>
            <CardHeader title="Accepted goods not yet credited" />
            {lines.length === 0 ? (
              <p className="px-5 py-4 text-sm text-muted">Everything accepted on this return has already been credited.</p>
            ) : (
              <div className="divide-y divide-border">
                {lines.map(({ line, left }) => (
                  <div key={line.id} className="grid items-end gap-3 p-5 md:grid-cols-12">
                    <p className="text-sm md:col-span-8"><span className="font-mono text-xs">{line.product.part_number}</span> {line.product.description}<span className="block text-xs text-muted">Can credit {formatQuantity(fromUnits(left))}</span></p>
                    <LField label="Quantity" className="md:col-span-4"><Input inputMode="decimal" value={quantities[line.id] ?? ""} onChange={(e) => setQuantities((q) => ({ ...q, [line.id]: e.target.value }))} /></LField>
                  </div>
                ))}
              </div>
            )}
          </Card>
          {Object.keys(errors).length > 0 && (
            <ul className="rounded-control border border-danger/30 bg-danger-soft p-3 text-sm text-danger" role="alert">
              {Object.entries(errors).map(([field, messages]) => <li key={field}>{messages[0]}</li>)}
            </ul>
          )}
          <div className="flex justify-end">
            <Button disabled={chosen.length === 0 || over} loading={mutation.isPending} onClick={() => { setErrors({}); mutation.mutate(); }}>Save draft credit note</Button>
          </div>
        </div>
      )}
    </RequirePermission>
  );
}
