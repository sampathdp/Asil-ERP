"use client";

import { useQuery } from "@tanstack/react-query";
import { useState } from "react";
import { RequirePermission } from "@/components/layout/require-permission";
import { showCell } from "@/components/sales/sales-reports-view";
import { DataTable, TablePagination, type Column } from "@/components/tables/data-table";
import { Input, Select } from "@/components/ui/form-controls";
import { Card, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import { returnsReports } from "@/lib/customer-returns";
import { formatAmount } from "@/lib/money";
import { Permission } from "@/lib/permissions";
import { humanize } from "@/lib/purchasing";
import type { SalesReportResponse } from "@/lib/sales-types";

const MONEY = /(value|total|subtotal|tax_total|unit_price|unit_cost|credited)$/;
type Row = SalesReportResponse["data"][number];

export function ReturnsReportsView() {
  const [slug, setSlug] = useState(returnsReports[0]!.slug);
  const [page, setPage] = useState(1);
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const report = useQuery({
    queryKey: ["customer-returns", "report", slug, page, from, to],
    queryFn: () => api.get<SalesReportResponse>(`/customer-returns/reports/${slug}`, { query: { page, per_page: 25, filter: { date_from: from || undefined, date_to: to || undefined } } }),
    placeholderData: (previous) => previous,
  });
  const sample = report.data?.data[0];
  const columns: Column<Row>[] = sample
    ? Object.keys(sample).filter((k) => k !== "id").map((key) => ({ key, header: humanize(key), className: MONEY.test(key) ? "text-right" : undefined, cell: (row: Row) => showCell(key, row[key] ?? null) }))
    : [];
  const totals = report.data?.meta?.totals;

  return (
    <RequirePermission anyOf={[Permission.CustomerReturnReportsView]}>
      <PageHeader title="Return reports" description="Calculated from returns, dispositions and credit notes. Money columns appear only if you may see them." />
      <Card>
        <div className="flex flex-wrap items-center gap-3 border-b border-border p-4">
          <Select aria-label="Report" className="w-80" value={slug} onChange={(e) => { setSlug(e.target.value); setPage(1); }}>
            {returnsReports.map((r) => <option key={r.slug} value={r.slug}>{r.label}</option>)}
          </Select>
          <Input aria-label="From date" type="date" className="w-40" value={from} onChange={(e) => { setFrom(e.target.value); setPage(1); }} />
          <Input aria-label="To date" type="date" className="w-40" value={to} onChange={(e) => { setTo(e.target.value); setPage(1); }} />
        </div>
        <DataTable columns={columns} rows={report.data?.data} rowKey={(row) => JSON.stringify(row)} isLoading={report.isPending} error={report.error} onRetry={() => report.refetch()} emptyTitle="Nothing to report" emptyDescription="No records match the report and date range." />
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
