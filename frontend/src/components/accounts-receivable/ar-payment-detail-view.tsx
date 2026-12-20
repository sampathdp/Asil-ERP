"use client";

import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import Link from "next/link";
import { useState } from "react";
import { toast } from "sonner";
import { ChequeStatusBadge, Money, PaymentStatusBadge } from "@/components/accounts-receivable/ar-bits";
import { RequirePermission } from "@/components/layout/require-permission";
import { DetailList } from "@/components/master-data/detail-list";
import { ReasonDialog } from "@/components/master-data/reason-dialog";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Input } from "@/components/ui/form-controls";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { type ArPayment, type PaymentAction, availablePaymentActions } from "@/lib/accounts-receivable";
import { api, newIdempotencyKey } from "@/lib/api/client";
import type { ApiItem } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { errorMessage } from "@/lib/forms";
import { Permission } from "@/lib/permissions";
import { humanize } from "@/lib/purchasing";

/** One payment: status, cheque, allocations and the actions the user may take now. */
export function ArPaymentDetailView({ id }: { id: string }) {
  const { can } = useAuth();
  const queryClient = useQueryClient();
  const base = `/accounts-receivable/payments/${id}`;
  const [reasonFor, setReasonFor] = useState<PaymentAction | null>(null);
  const [verifying, setVerifying] = useState(false);
  const [received, setReceived] = useState("");
  const [releasing, setReleasing] = useState<string | null>(null);

  const query = useQuery({ queryKey: ["accounts-receivable", "payment", id], queryFn: () => api.get<ApiItem<ArPayment>>(base).then((r) => r.data) });
  const refresh = () => void queryClient.invalidateQueries({ queryKey: ["accounts-receivable"] });
  const done = (message?: string) => { toast.success(message ?? "Saved."); setReasonFor(null); setVerifying(false); setReleasing(null); refresh(); };
  const failed = (error: unknown) => { setReasonFor(null); setReleasing(null); toast.error(errorMessage(error)); };

  const act = useMutation({
    mutationFn: ({ action, body }: { action: string; body?: Record<string, string> }) => api.post<{ message?: string }>(`${base}/${action}`, body, action === "verify" ? { idempotencyKey: newIdempotencyKey() } : undefined),
    onSuccess: (r) => done(r.message),
    onError: failed,
  });
  const allocate = useMutation({
    mutationFn: () => api.post<{ message?: string }>(`${base}/allocations`, { strategy: "oldest_due_first" }, { idempotencyKey: newIdempotencyKey() }),
    onSuccess: (r) => done(r.message),
    onError: failed,
  });
  const release = useMutation({
    mutationFn: ({ allocation, reason }: { allocation: string; reason: string }) => api.post<{ message?: string }>(`${base}/allocations/${allocation}/release`, { reason }),
    onSuccess: (r) => done(r.message),
    onError: failed,
  });

  const p = query.data;
  const actions = p ? availablePaymentActions(p, can) : [];
  const canAllocate = p && p.status === "verified" && Number(p.unallocated_amount) > 0 && can(Permission.PaymentAllocationsAllocate);

  const run = (a: PaymentAction) => {
    if (a.reason) setReasonFor(a);
    else if (a.action === "verify") { setReceived(p?.amount ?? ""); setVerifying(true); }
    else act.mutate({ action: a.action });
  };

  return (
    <RequirePermission anyOf={[Permission.CustomerPaymentsView, Permission.BankTransfersView, Permission.CollectionsView]}>
      {query.isPending ? (
        <Spinner label="Loading payment" />
      ) : query.error ? (
        <ErrorState error={query.error} onRetry={() => query.refetch()} />
      ) : (
        p && (
          <div className="space-y-6">
            <PageHeader
              title={p.number}
              description={p.customer.name}
              actions={
                <div className="flex flex-wrap gap-2">
                  {actions.map((a) => <Button key={a.action} variant={a.danger ? "secondary" : "primary"} loading={act.isPending && act.variables?.action === a.action} onClick={() => run(a)}>{a.label}</Button>)}
                  {canAllocate && <Button loading={allocate.isPending} onClick={() => allocate.mutate()}>Allocate to oldest invoices</Button>}
                  {["verified", "reversed"].includes(p.status) && <Link href={`/accounts-receivable/payments/${p.id}/receipt`}><Button variant="secondary">Receipt</Button></Link>}
                </div>
              }
            />
            <Card>
              <CardHeader title="Summary" />
              <div className="p-5">
                <DetailList
                  items={[
                    { label: "Status", value: <PaymentStatusBadge status={p.status} label={p.status_label} /> },
                    { label: "Method", value: p.method_label },
                    { label: "Amount", value: <Money value={p.amount} currency={p.currency_code} /> },
                    { label: "Allocated", value: <Money value={p.allocated_amount} currency={p.currency_code} /> },
                    { label: "Unallocated", value: <Money value={p.unallocated_amount} currency={p.currency_code} /> },
                    { label: "Collection date", value: p.collection_date },
                    { label: "Representative", value: p.representative ?? "—" },
                    { label: "Reference", value: p.reference ?? "—" },
                    ...(p.method === "bank_transfer" ? [{ label: "Bank", value: p.bank_name ?? "—" }, { label: "Transfer date", value: p.transfer_date ?? "—" }] : []),
                  ]}
                />
              </div>
              {p.status_reason && <p className="border-t border-border px-5 py-3 text-sm text-muted">Reason: {p.status_reason}</p>}
              {p.status === "submitted" && p.method === "bank_transfer" && <p className="border-t border-border px-5 py-3 text-sm text-warning">Not verified. This transfer is not counted as received.</p>}
              {p.status === "pending_clearance" && <p className="border-t border-border px-5 py-3 text-sm text-warning">The cheque has not cleared. The customer balance is unchanged.</p>}
            </Card>
            {p.discrepancy && (
              <Card>
                <CardHeader title="Collection discrepancy" />
                <div className="p-5 text-sm">Reported <Money value={p.discrepancy.reported_amount} />, received <Money value={p.discrepancy.received_amount} />, difference <Money value={p.discrepancy.difference} />. {humanize(p.discrepancy.status)}.</div>
              </Card>
            )}
            {p.cheque && (
              <Card>
                <CardHeader title="Cheque" />
                <div className="flex flex-wrap items-center justify-between gap-3 p-5 text-sm">
                  <span>{p.cheque.cheque_number} · {p.cheque.bank_name} · dated {p.cheque.cheque_date}</span>
                  <span className="flex items-center gap-3"><ChequeStatusBadge status={p.cheque.status} label={p.cheque.status_label} /><Link className="hover:underline" href={`/accounts-receivable/cheques/${p.cheque.id}`}>Open</Link></span>
                </div>
              </Card>
            )}
            <Card>
              <CardHeader title="Allocations" />
              {(p.allocations ?? []).length === 0 ? (
                <p className="px-5 py-4 text-sm text-muted">Not allocated to any invoice. The amount stays on the account as unallocated credit.</p>
              ) : (
                <ul className="divide-y divide-border text-sm">
                  {(p.allocations ?? []).map((a) => (
                    <li key={a.id} className="flex flex-wrap items-center justify-between gap-2 px-5 py-2">
                      <span>{a.invoice.number} · {humanize(a.status)}{a.release_reason && <span className="text-muted"> — {a.release_reason}</span>}</span>
                      <span className="flex items-center gap-3">
                        <Money value={a.amount} currency={p.currency_code} />
                        {a.status !== "released" && can(Permission.PaymentAllocationsReverse) && <Button variant="secondary" onClick={() => setReleasing(a.id)}>Reverse</Button>}
                      </span>
                    </li>
                  ))}
                </ul>
              )}
            </Card>
            {reasonFor && (
              <ReasonDialog title={`${reasonFor.label}: ${p.number}`} description="The reason is stored in the payment history and the audit log." confirmLabel={reasonFor.label} loading={act.isPending} onConfirm={(reason) => act.mutate({ action: reasonFor.action, body: { reason } })} onClose={() => setReasonFor(null)} />
            )}
            {releasing && (
              <ReasonDialog title="Reverse allocation" confirmLabel="Reverse allocation" loading={release.isPending} onConfirm={(reason) => release.mutate({ allocation: releasing, reason })} onClose={() => setReleasing(null)} />
            )}
            {verifying && (
              <Dialog
                open
                onClose={() => setVerifying(false)}
                title={`Verify receipt: ${p.number}`}
                description="Enter the amount actually received. A difference from the reported amount is recorded as a discrepancy."
                footer={<><Button variant="secondary" onClick={() => setVerifying(false)}>Cancel</Button><Button loading={act.isPending} onClick={() => act.mutate({ action: "verify", body: { received_amount: received } })}>Verify</Button></>}
              >
                <Input aria-label="Received amount" inputMode="decimal" value={received} onChange={(e) => setReceived(e.target.value)} />
              </Dialog>
            )}
          </div>
        )
      )}
    </RequirePermission>
  );
}
