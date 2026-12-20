"use client";

import { useQuery } from "@tanstack/react-query";
import { useState } from "react";
import { RequirePermission } from "@/components/layout/require-permission";
import { DataTable, TablePagination, type Column } from "@/components/tables/data-table";
import { Input, Select } from "@/components/ui/form-controls";
import { Card, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import { useAuth } from "@/lib/auth/auth-context";
import { humanize, importReports } from "@/lib/imports";
import type { ReportResponse } from "@/lib/imports-types";
import { formatAmount } from "@/lib/money";
import { Permission } from "@/lib/permissions";

const MONEY = /(amount|total|cost|value|price|charges|freight|customs|insurance|variance|rounding|posted|unabsorbed)/;
const HIDDEN = new Set(["id"]);
type Row = ReportResponse["data"][number];

function show(column: string, value: string | number | boolean | null): string {
  if (value === null || value === "") return "—";
  if (typeof value === "boolean") return value ? "Yes" : "No";
  if (typeof value === "string" && MONEY.test(column) && /^-?\d+(\.\d+)?$/.test(value)) return formatAmount(value);
  if (typeof value === "string" && /^[a-z]+(_[a-z]+)+$/.test(value)) return humanize(value);
  return String(value);
}

export function ImportsReportsView() {
  const { can } = useAuth();
  const available = importReports.filter((r) => !r.financial || can(Permission.ImportReportsViewFinancials));
  const [slug, setSlug] = useState(available[0]?.slug ?? "shipment-register");
  const [page, setPage] = useState(1);
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");

  const report = useQuery({
    queryKey: ["imports", "report", slug, page, from, to],
    queryFn: () => api.get<ReportResponse>(`/imports/reports/${slug}`, { query: { page, per_page: 25, filter: { date_from: from || undefined, date_to: to || undefined } } }),
    placeholderData: (previous) => previous,
  });

  const sample = report.data?.data[0];
  const columns: Column<Row>[] = sample
    ? Object.keys(sample).filter((k) => !HIDDEN.has(k)).map((key) => ({ key, header: humanize(key), className: MONEY.test(key) ? "text-right" : undefined, cell: (row: Row) => show(key, row[key] ?? null) }))
    : [];
  const totals = report.data?.meta?.totals;

  return (
    <RequirePermission anyOf={[Permission.ImportReportsView]}>
      <PageHeader title="Import reports" description="Calculated from shipments, charges and landed-cost calculations. Money columns appear only if you may see them." />
      <Card>
        <div className="flex flex-wrap items-center gap-3 border-b border-border p-4">
          <Select aria-label="Report" className="w-72" value={slug} onChange={(e) => { setSlug(e.target.value); setPage(1); }}>
            {available.map((r) => <option key={r.slug} value={r.slug}>{r.label}</option>)}
          </Select>
          <Input aria-label="From date" type="date" className="w-40" value={from} onChange={(e) => { setFrom(e.target.value); setPage(1); }} />
          <Input aria-label="To date" type="date" className="w-40" value={to} onChange={(e) => { setTo(e.target.value); setPage(1); }} />
        </div>
        <DataTable
          columns={columns}
          rows={report.data?.data}
          rowKey={(row) => JSON.stringify(row)}
          isLoading={report.isPending}
          error={report.error}
          onRetry={() => report.refetch()}
          emptyTitle="Nothing to report"
          emptyDescription="No records match the report and date range."
        />
        {totals && Object.values(totals).some((v) => v !== null) && (
          <p className="border-t border-border px-5 py-3 text-sm text-ink-soft">
            Totals: {Object.entries(totals).filter(([, v]) => v !== null).map(([k, v]) => `${humanize(k)} ${formatAmount(v as string)}`).join(" · ")}
          </p>
        )}
        <TablePagination pagination={report.data?.meta?.pagination} onPageChange={setPage} />
      </Card>
    </RequirePermission>
  );
}
