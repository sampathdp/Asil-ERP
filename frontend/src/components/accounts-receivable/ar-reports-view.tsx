"use client";

import { useQuery } from "@tanstack/react-query";
import { useState } from "react";
import { RequirePermission } from "@/components/layout/require-permission";
import { Input, Select } from "@/components/ui/form-controls";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, PageHeader } from "@/components/ui/surface";
import { reportNames } from "@/lib/accounts-receivable";
import { api } from "@/lib/api/client";
import type { ApiItem } from "@/lib/api/types";
import { Permission } from "@/lib/permissions";
import { humanize } from "@/lib/purchasing";

interface Report { name: string; rows: Record<string, unknown>[]; totals?: Record<string, unknown> }

const cell = (v: unknown) => (v === null || v === undefined ? "—" : typeof v === "object" ? JSON.stringify(v) : String(v));

/** Any of the receivable reports, shown as a table. Amounts are decimal strings and are never re-computed here. */
export function ArReportsView() {
  const [name, setName] = useState(reportNames[0].name);
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const query = useQuery({
    queryKey: ["accounts-receivable", "report", name, from, to],
    queryFn: () => api.get<ApiItem<Report>>(`/accounts-receivable/reports/${name}`, { query: { date_from: from || undefined, date_to: to || undefined } }).then((r) => r.data),
  });
  const rows = query.data?.rows ?? [];
  const columns = rows.length > 0 ? Object.keys(rows[0]).filter((k) => typeof rows[0][k] !== "object" || rows[0][k] === null) : [];
  return (
    <RequirePermission anyOf={[Permission.ReceivableReportsView]}>
      <PageHeader title="Receivable reports" description="Reports follow your branch and customer access." />
      <Card>
        <div className="flex flex-wrap gap-3 border-b border-border p-4">
          <Select aria-label="Report" className="w-80" value={name} onChange={(e) => setName(e.target.value)}>
            {reportNames.map((r) => <option key={r.name} value={r.name}>{r.label}</option>)}
          </Select>
          <Input aria-label="From date" type="date" className="w-40" value={from} onChange={(e) => setFrom(e.target.value)} />
          <Input aria-label="To date" type="date" className="w-40" value={to} onChange={(e) => setTo(e.target.value)} />
        </div>
        {query.isPending ? (
          <Spinner label="Running report" />
        ) : query.error ? (
          <ErrorState error={query.error} onRetry={() => query.refetch()} />
        ) : rows.length === 0 ? (
          <p className="px-5 py-6 text-sm text-muted">No rows for this report and period.</p>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="border-b border-border text-left text-xs uppercase text-muted"><tr>{columns.map((c) => <th key={c} className="px-4 py-2">{humanize(c)}</th>)}</tr></thead>
              <tbody className="divide-y divide-border">{rows.map((r, i) => <tr key={i}>{columns.map((c) => <td key={c} className="px-4 py-2 tabular-nums">{cell(r[c])}</td>)}</tr>)}</tbody>
            </table>
          </div>
        )}
      </Card>
    </RequirePermission>
  );
}
