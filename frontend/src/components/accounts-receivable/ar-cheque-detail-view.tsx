"use client";

import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import Link from "next/link";
import { useState } from "react";
import { toast } from "sonner";
import { ChequeStatusBadge, Money } from "@/components/accounts-receivable/ar-bits";
import { RequirePermission } from "@/components/layout/require-permission";
import { DetailList } from "@/components/master-data/detail-list";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Input } from "@/components/ui/form-controls";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import type { ArCheque } from "@/lib/accounts-receivable";
import { api, newIdempotencyKey } from "@/lib/api/client";
import type { ApiItem } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { errorMessage } from "@/lib/forms";
import { Permission } from "@/lib/permissions";

const today = () => new Date().toISOString().slice(0, 10);
type Step = "deposit" | "clear" | "dishonour";

/** One cheque with its lifecycle. Clearing reduces the balance; dishonouring never does. */
export function ArChequeDetailView({ id }: { id: string }) {
  const { can } = useAuth();
  const queryClient = useQueryClient();
  const [step, setStep] = useState<Step | null>(null);
  const [account, setAccount] = useState("");
  const [date, setDate] = useState(today());
  const [reason, setReason] = useState("");
  const query = useQuery({ queryKey: ["accounts-receivable", "cheque", id], queryFn: () => api.get<ApiItem<ArCheque>>(`/accounts-receivable/cheques/${id}`).then((r) => r.data) });

  const mutation = useMutation({
    mutationFn: (s: Step) => {
      const body = s === "deposit" ? { deposit_account: account, deposited_on: date } : s === "clear" ? { cleared_on: date } : { reason, dishonoured_on: date };
      return api.post<{ message?: string }>(`/accounts-receivable/cheques/${id}/${s}`, body, s === "clear" ? { idempotencyKey: newIdempotencyKey() } : undefined);
    },
    onSuccess: (r) => { toast.success(r.message ?? "Saved."); setStep(null); void queryClient.invalidateQueries({ queryKey: ["accounts-receivable"] }); },
    onError: (e) => toast.error(errorMessage(e)),
  });

  const c = query.data;
  const titles: Record<Step, string> = { deposit: "Record deposit", clear: "Record clearance", dishonour: "Record dishonour" };
  const valid = step === "deposit" ? account.trim() !== "" : step === "dishonour" ? reason.trim().length >= 3 : true;

  return (
    <RequirePermission anyOf={[Permission.CustomerChequesView]}>
      {query.isPending ? (
        <Spinner label="Loading cheque" />
      ) : query.error ? (
        <ErrorState error={query.error} onRetry={() => query.refetch()} />
      ) : (
        c && (
          <div className="space-y-6">
            <PageHeader
              title={`Cheque ${c.cheque_number}`}
              description={c.customer.name}
              actions={
                <div className="flex flex-wrap gap-2">
                  {c.status === "received" && can(Permission.CustomerChequesDeposit) && <Button onClick={() => setStep("deposit")}>Record deposit</Button>}
                  {["received", "deposited"].includes(c.status) && can(Permission.CustomerChequesClear) && <Button onClick={() => setStep("clear")}>Record clearance</Button>}
                  {["received", "deposited"].includes(c.status) && can(Permission.CustomerChequesDishonour) && <Button variant="secondary" onClick={() => setStep("dishonour")}>Record dishonour</Button>}
                </div>
              }
            />
            <Card>
              <CardHeader title="Cheque" />
              <div className="p-5">
                <DetailList
                  items={[
                    { label: "Status", value: <ChequeStatusBadge status={c.status} label={c.status_label} /> },
                    { label: "Amount", value: <Money value={c.amount} /> },
                    { label: "Bank", value: `${c.bank_name}${c.bank_branch ? `, ${c.bank_branch}` : ""}` },
                    { label: "Cheque date", value: c.cheque_date },
                    { label: "Received", value: c.received_date },
                    { label: "Deposited", value: c.deposited_on ? `${c.deposited_on}${c.deposit_account ? ` · ${c.deposit_account}` : ""}` : "—" },
                    { label: "Cleared", value: c.cleared_on ?? "—" },
                    { label: "Dishonoured", value: c.dishonoured_on ?? "—" },
                    { label: "Payment", value: <Link className="hover:underline" href={`/accounts-receivable/payments/${c.payment.id}`}>{c.payment.number}</Link> },
                  ]}
                />
              </div>
              {c.status_reason && <p className="border-t border-border px-5 py-3 text-sm text-muted">Reason: {c.status_reason}</p>}
            </Card>
            {step && (
              <Dialog
                open
                onClose={() => setStep(null)}
                title={titles[step]}
                footer={<><Button variant="secondary" onClick={() => setStep(null)}>Cancel</Button><Button disabled={!valid} loading={mutation.isPending} onClick={() => mutation.mutate(step)}>{titles[step]}</Button></>}
              >
                <div className="space-y-3">
                  {step === "deposit" && <Input aria-label="Deposit account" placeholder="Deposit account" value={account} onChange={(e) => setAccount(e.target.value)} />}
                  <Input aria-label="Date" type="date" value={date} onChange={(e) => setDate(e.target.value)} />
                  {step === "dishonour" && <Input aria-label="Reason" placeholder="Reason (for example, insufficient funds)" value={reason} onChange={(e) => setReason(e.target.value)} />}
                </div>
              </Dialog>
            )}
          </div>
        )
      )}
    </RequirePermission>
  );
}
