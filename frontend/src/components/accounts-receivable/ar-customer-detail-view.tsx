"use client";

import { useQuery } from "@tanstack/react-query";
import Link from "next/link";
import { InvoiceStatusBadge, Money } from "@/components/accounts-receivable/ar-bits";
import { RequirePermission } from "@/components/layout/require-permission";
import { DetailList } from "@/components/master-data/detail-list";
import { Button } from "@/components/ui/button";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import type { ArAccount, ArInvoiceRow } from "@/lib/accounts-receivable";
import { api } from "@/lib/api/client";
import type { ApiItem } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { Permission } from "@/lib/permissions";

/** One customer's account: balances, open invoices and a way into the statement. */
export function ArCustomerDetailView({ id }: { id: string }) {
  const { can } = useAuth();
  const account = useQuery({ queryKey: ["accounts-receivable", "customer", id], queryFn: () => api.get<ApiItem<ArAccount>>(`/accounts-receivable/customers/${id}`).then((r) => r.data) });
  const invoices = useQuery({ queryKey: ["accounts-receivable", "customer", id, "invoices"], queryFn: () => api.get<ApiItem<ArInvoiceRow[]>>(`/accounts-receivable/customers/${id}/invoices`).then((r) => r.data) });
  const a = account.data;
  return (
    <RequirePermission anyOf={[Permission.ReceivablesView]}>
      {account.isPending ? (
        <Spinner label="Loading account" />
      ) : account.error ? (
        <ErrorState error={account.error} onRetry={() => account.refetch()} />
      ) : (
        a && (
          <div className="space-y-6">
            <PageHeader
              title={a.shop_name}
              description={`${a.code} · ${a.owner_name}`}
              actions={
                <div className="flex gap-2">
                  {can(Permission.StatementsView) && <Link href={`/accounts-receivable/statements/${a.customer_id}`}><Button variant="secondary">Statement</Button></Link>}
                  {can(Permission.CustomerPaymentsCreate) && <Link href={`/accounts-receivable/payments/create?customer=${a.customer_id}`}><Button>Record payment</Button></Link>}
                </div>
              }
            />
            <Card>
              <CardHeader title="Balances" />
              <div className="p-5">
                <DetailList
                  items={[
                    { label: "Outstanding balance", value: <Money value={a.outstanding_balance} currency={a.currency_code} /> },
                    { label: "Open invoices", value: <Money value={a.invoice_outstanding} currency={a.currency_code} /> },
                    { label: "Overdue", value: <Money value={a.overdue_balance} currency={a.currency_code} /> },
                    { label: "Unallocated credit", value: <Money value={a.unallocated_credit} currency={a.currency_code} /> },
                    { label: "Credit limit", value: <Money value={a.credit_limit} currency={a.currency_code} /> },
                    { label: "Available credit", value: <Money value={a.available_credit} currency={a.currency_code} /> },
                    { label: "Credit period", value: `${a.credit_period_days} days` },
                    { label: "Representative", value: a.representative ?? "—" },
                  ]}
                />
              </div>
            </Card>
            <Card>
              <CardHeader title="Invoices" />
              {invoices.data && invoices.data.length > 0 ? (
                <div className="overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead className="border-b border-border text-left text-xs uppercase text-muted">
                      <tr><th className="px-4 py-2">Invoice</th><th className="px-4 py-2">Date</th><th className="px-4 py-2">Due</th><th className="px-4 py-2 text-right">Total</th><th className="px-4 py-2 text-right">Outstanding</th><th className="px-4 py-2">Status</th></tr>
                    </thead>
                    <tbody className="divide-y divide-border">
                      {invoices.data.map((i) => (
                        <tr key={i.number}>
                          <td className="px-4 py-2 font-mono text-xs">{i.number}</td>
                          <td className="px-4 py-2">{i.invoice_date}</td>
                          <td className="px-4 py-2">{i.due_date}{i.days_overdue > 0 && <span className="ml-2 text-xs text-danger">{i.days_overdue} days late</span>}</td>
                          <td className="px-4 py-2 text-right"><Money value={i.total} currency={i.currency_code} /></td>
                          <td className="px-4 py-2 text-right"><Money value={i.outstanding} currency={i.currency_code} /></td>
                          <td className="px-4 py-2"><InvoiceStatusBadge status={i.payment_status} /></td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              ) : (
                <p className="px-5 py-4 text-sm text-muted">No posted invoices.</p>
              )}
            </Card>
          </div>
        )
      )}
    </RequirePermission>
  );
}
