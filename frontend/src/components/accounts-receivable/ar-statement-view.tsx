"use client";

import { useQuery } from "@tanstack/react-query";
import { useState } from "react";
import { Money } from "@/components/accounts-receivable/ar-bits";
import { RequirePermission } from "@/components/layout/require-permission";
import { Button } from "@/components/ui/button";
import { Input, Select } from "@/components/ui/form-controls";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, PageHeader } from "@/components/ui/surface";
import type { ArStatement } from "@/lib/accounts-receivable";
import { api } from "@/lib/api/client";
import type { ApiItem } from "@/lib/api/types";
import { Permission } from "@/lib/permissions";

/** Customer statement for a period. Printing uses the browser; no file is stored. */
export function ArStatementView({ id }: { id: string }) {
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const [mode, setMode] = useState("all");
  const query = useQuery({
    queryKey: ["accounts-receivable", "statement", id, from, to, mode],
    queryFn: () => api.get<ApiItem<ArStatement>>(`/accounts-receivable/customers/${id}/statement`, { query: { date_from: from || undefined, date_to: to || undefined, mode } }).then((r) => r.data),
  });
  const s = query.data;
  const cur = s?.customer.currency_code;
  return (
    <RequirePermission anyOf={[Permission.StatementsView]}>
      <div className="print:hidden">
        <PageHeader title="Customer statement" actions={<Button onClick={() => window.print()} disabled={!s}>Print</Button>} />
        <div className="mb-4 flex flex-wrap gap-3">
          <Input aria-label="From date" type="date" className="w-40" value={from} onChange={(e) => setFrom(e.target.value)} />
          <Input aria-label="To date" type="date" className="w-40" value={to} onChange={(e) => setTo(e.target.value)} />
          <Select aria-label="Statement mode" className="w-52" value={mode} onChange={(e) => setMode(e.target.value)}>
            <option value="all">All transactions</option>
            <option value="outstanding">Outstanding only</option>
          </Select>
        </div>
      </div>
      {query.isPending ? (
        <Spinner label="Loading statement" />
      ) : query.error ? (
        <ErrorState error={query.error} onRetry={() => query.refetch()} />
      ) : (
        s && (
          <Card>
            <div className="space-y-4 p-6 text-sm">
              <div className="flex flex-wrap justify-between gap-4">
                <div><p className="text-lg font-semibold">{s.company.name}</p><p className="text-muted">{s.company.address}</p>{s.company.phone && <p className="text-muted">{s.company.phone}</p>}</div>
                <div className="text-right"><p className="font-medium">{s.customer.shop_name} ({s.customer.code})</p><p className="text-muted">{s.customer.address}</p><p className="text-muted">{s.period.from} to {s.period.to}</p></div>
              </div>
              <table className="w-full">
                <thead className="border-b border-border text-left text-xs uppercase text-muted">
                  <tr><th className="py-2">Date</th><th className="py-2">Reference</th><th className="py-2">Description</th><th className="py-2 text-right">Debit</th><th className="py-2 text-right">Credit</th><th className="py-2 text-right">Balance</th></tr>
                </thead>
                <tbody className="divide-y divide-border">
                  <tr><td className="py-2" colSpan={5}>Opening balance</td><td className="py-2 text-right"><Money value={s.opening_balance} currency={cur} /></td></tr>
                  {s.lines.map((l, i) => (
                    <tr key={`${l.reference}-${i}`}>
                      <td className="py-2">{l.date}</td><td className="py-2 font-mono text-xs">{l.reference ?? "—"}</td><td className="py-2">{l.description ?? l.type}</td>
                      <td className="py-2 text-right"><Money value={l.debit} currency={cur} /></td><td className="py-2 text-right"><Money value={l.credit} currency={cur} /></td><td className="py-2 text-right"><Money value={l.balance} currency={cur} /></td>
                    </tr>
                  ))}
                </tbody>
                <tfoot>
                  <tr className="border-t border-border font-medium"><td className="py-2" colSpan={3}>Closing balance</td><td className="py-2 text-right"><Money value={s.total_debits} currency={cur} /></td><td className="py-2 text-right"><Money value={s.total_credits} currency={cur} /></td><td className="py-2 text-right"><Money value={s.closing_balance} currency={cur} /></td></tr>
                </tfoot>
              </table>
            </div>
          </Card>
        )
      )}
    </RequirePermission>
  );
}
