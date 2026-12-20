"use client";

import { useMutation, useQuery } from "@tanstack/react-query";
import { Money } from "@/components/accounts-receivable/ar-bits";
import { RequirePermission } from "@/components/layout/require-permission";
import { Button } from "@/components/ui/button";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card } from "@/components/ui/surface";
import type { ArPayment } from "@/lib/accounts-receivable";
import { api } from "@/lib/api/client";
import type { ApiItem } from "@/lib/api/types";
import { Permission } from "@/lib/permissions";

interface Receipt {
  receipt_number: string;
  void: boolean;
  company: { name: string; address: string; phone: string | null };
  customer: { code: string; name: string; owner: string; address: string };
  payment: ArPayment;
  prints: number;
}

/** Printable receipt of a verified payment. Every print is logged; the receipt number never changes. */
export function ArReceiptView({ id }: { id: string }) {
  const base = `/accounts-receivable/payments/${id}/receipt`;
  const query = useQuery({ queryKey: ["accounts-receivable", "receipt", id], queryFn: () => api.get<ApiItem<Receipt>>(base).then((r) => r.data) });
  const logPrint = useMutation({ mutationFn: () => api.post(`${base}/print`), onSettled: () => window.print() });
  const r = query.data;
  return (
    <RequirePermission anyOf={[Permission.CustomerPaymentsView, Permission.BankTransfersView, Permission.CollectionsView]}>
      {query.isPending ? (
        <Spinner label="Loading receipt" />
      ) : query.error ? (
        <ErrorState error={query.error} onRetry={() => query.refetch()} />
      ) : (
        r && (
          <div className="mx-auto max-w-xl space-y-4">
            <div className="flex justify-end print:hidden"><Button loading={logPrint.isPending} onClick={() => logPrint.mutate()}>Print receipt</Button></div>
            <Card>
              <div className="space-y-4 p-6 text-sm">
                {r.void && <p className="rounded-control border border-danger/40 p-2 text-center font-semibold text-danger">VOID. This payment was reversed.</p>}
                <div className="text-center"><p className="text-lg font-semibold">{r.company.name}</p><p className="text-muted">{r.company.address}</p>{r.company.phone && <p className="text-muted">{r.company.phone}</p>}</div>
                <p className="text-center text-base font-semibold">Receipt {r.receipt_number}</p>
                <dl className="grid grid-cols-2 gap-y-2">
                  <dt className="text-muted">Received from</dt><dd className="text-right">{r.customer.name} ({r.customer.code})</dd>
                  <dt className="text-muted">Date</dt><dd className="text-right">{r.payment.collection_date}</dd>
                  <dt className="text-muted">Method</dt><dd className="text-right">{r.payment.method_label}</dd>
                  <dt className="text-muted">Reference</dt><dd className="text-right">{r.payment.reference ?? "—"}</dd>
                  <dt className="text-muted">Amount</dt><dd className="text-right text-base font-semibold"><Money value={r.payment.amount} currency={r.payment.currency_code} /></dd>
                </dl>
                {(r.payment.allocations ?? []).filter((a) => a.status !== "released").length > 0 && (
                  <div>
                    <p className="mb-1 font-medium">Applied to</p>
                    <ul>{(r.payment.allocations ?? []).filter((a) => a.status !== "released").map((a) => <li key={a.id} className="flex justify-between"><span>{a.invoice.number}</span><Money value={a.amount} currency={r.payment.currency_code} /></li>)}</ul>
                  </div>
                )}
              </div>
            </Card>
          </div>
        )
      )}
    </RequirePermission>
  );
}
