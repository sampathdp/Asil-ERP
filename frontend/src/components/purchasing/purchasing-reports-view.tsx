"use client";

import { useQuery } from "@tanstack/react-query";
import { useState } from "react";
import { RequirePermission } from "@/components/layout/require-permission";
import { DataTable, TablePagination, type Column } from "@/components/tables/data-table";
import { Input, Select } from "@/components/ui/form-controls";
import { Card, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import { useAuth } from "@/lib/auth/auth-context";
import { formatAmount } from "@/lib/money";
import { Permission } from "@/lib/permissions";
import { humanize } from "@/lib/purchasing";
import type { ReportResponse } from "@/lib/purchasing-types";

const reports: { slug: string; label: string; financial?: boolean }[] = [
  { slug: "purchase-orders", label: "Purchase orders" },
  { slug: "outstanding-orders", label: "Outstanding orders" },
  { slug: "goods-received", label: "Goods received" },
  { slug: "pending-invoices", label: "Received, not yet invoiced" },
  { slug: "rejected-goods", label: "Rejected and damaged goods" },
  { slug: "monthly-purchases", label: "Orders by month" },
  { slug: "supplier-invoices", label: "Supplier invoices", financial: true },
  { slug: "overdue-invoices", label: "Overdue invoices", financial: true },
  { slug: "payables-ageing", label: "Payables ageing", financial: true },
  { slug: "payables-by-supplier", label: "Payables by supplier", financial: true },
  { slug: "supplier-purchases", label: "Purchases by supplier", financial: true },
  { slug: "supplier-payments", label: "Supplier payments", financial: true },
  { slug: "cheques", label: "Cheques", financial: true },
  { slug: "credit-notes", label: "Supplier credit notes", financial: true },
  { slug: "price-variances", label: "Invoice matching variances", financial: true },
];

const MONEY = /(total|amount|outstanding|settled|bucket|days_\d|days_over|invoiced|purchases|allocated)/;
const HIDDEN = new Set(["id"]);

type Row = ReportResponse["data"][number];

/** Money-looking decimal strings are formatted; everything else is shown as is. */
function show(column: string, value: string | number | boolean | null): string {
  if (value === null || value === "") return "—";
  if (typeof value === "boolean") return value ? "Yes" : "No";
  if (typeof value === "string" && MONEY.test(column) && /^-?\d+(\.\d+)?$/.test(value)) return formatAmount(value);
  if (typeof value === "string" && /^[a-z]+(_[a-z]+)+$/.test(value)) return humanize(value);
  return String(value);
}

export function PurchasingReportsView() {
  const { can } = useAuth();
  const available = reports.filter((r) => !r.financial || can(Permission.PurchasingReportsViewFinancials));
  const [slug, setSlug] = useState(available[0]?.slug ?? "purchase-orders");
  const [page, setPage] = useState(1);
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");

  const report = useQuery({
    queryKey: ["purchasing", "report", slug, page, from, to],
    queryFn: () =>
      api.get<ReportResponse>(`/purchasing/reports/${slug}`, {
        query: { page, per_page: 25, filter: { date_from: from || undefined, date_to: to || undefined } },
      }),
    placeholderData: (previous) => previous,
  });

  const sample = report.data?.data[0];
  const columns: Column<Row>[] = sample
    ? Object.keys(sample)
        .filter((key) => !HIDDEN.has(key))
        .map((key) => ({ key, header: humanize(key), className: MONEY.test(key) ? "text-right" : undefined, cell: (row: Row) => show(key, row[key] ?? null) }))
    : [];
  const totals = report.data?.meta?.totals;

  return (
    <RequirePermission anyOf={[Permission.PurchasingReportsView]}>
      <PageHeader title="Purchasing reports" description="Calculated from the purchasing documents. Money columns appear only if you may see them." />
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
