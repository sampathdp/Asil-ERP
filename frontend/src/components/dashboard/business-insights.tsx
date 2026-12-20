"use client";

import { useQuery } from "@tanstack/react-query";
import { ArrowDownRight, ArrowUpRight, type LucideIcon, Banknote, Boxes, ReceiptText, ShoppingCart, TrendingUp } from "lucide-react";
import { type ReactNode, useMemo } from "react";
import { type Point, type Slice, ColumnChart, DonutChart, HorizontalBars, LineChart, compactNumber } from "@/components/charts/charts";
import { Card, CardHeader } from "@/components/ui/surface";
import { EmptyState, ErrorState, Skeleton } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import type { ApiItem, InventorySummary } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { formatAmount } from "@/lib/money";
import { Permission } from "@/lib/permissions";
import { cn, humanize } from "@/lib/utils";

/* ---------- data helpers ---------- */

type Row = Record<string, string | number | null | undefined>;
interface Paged { data: Row[] }

const MONTHS = 12;

function monthKeys(): string[] {
  const now = new Date();
  return Array.from({ length: MONTHS }, (_, i) => {
    const d = new Date(now.getFullYear(), now.getMonth() - (MONTHS - 1 - i), 1);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}`;
  });
}

const monthLabel = (key: string) =>
  new Date(`${key}-01T00:00:00`).toLocaleString("en", { month: "short" });

function rangeFrom(): string {
  return `${monthKeys()[0]}-01`;
}

const num = (value: unknown) => {
  const n = Number(value);
  return Number.isFinite(n) ? n : 0;
};

/** Reports can span currencies; charts show the one carrying the most value. */
function dominantCurrency(rows: Row[], valueKey: string): string {
  const totals = new Map<string, number>();
  for (const row of rows) {
    const currency = String(row.currency_code ?? "");
    totals.set(currency, (totals.get(currency) ?? 0) + num(row[valueKey]));
  }
  return [...totals.entries()].sort((a, b) => b[1] - a[1])[0]?.[0] ?? "";
}

function useReport(enabled: boolean, key: string, path: string, query?: Record<string, unknown>) {
  return useQuery({
    queryKey: ["dashboard", key],
    enabled,
    staleTime: 60_000,
    queryFn: () => api.get<Paged>(path, { query: { per_page: 100, ...query } as never }),
  });
}

const dateFilter = { filter: { date_from: rangeFrom() } };

/* ---------- presentational pieces ---------- */

function Panel({ title, description, children, className }: { title: string; description?: string; children: ReactNode; className?: string }) {
  return (
    <Card className={className}>
      <CardHeader title={title} description={description} />
      <div className="p-5">{children}</div>
    </Card>
  );
}

function PanelState({ query, empty, children }: { query: { isPending: boolean; isError: boolean; error: unknown; refetch: () => unknown; fetchStatus?: string }; empty: boolean; children: ReactNode }) {
  if (query.isPending && query.fetchStatus !== "idle") return <Skeleton className="h-56 rounded-card" />;
  if (query.isError) return <ErrorState error={query.error} onRetry={() => query.refetch()} />;
  if (empty) return <EmptyState title="No data yet" description="Figures appear here once documents are posted." />;
  return <>{children}</>;
}

function Kpi({ icon: Icon, label, value, note, trend, tone = "primary" }: {
  icon: LucideIcon; label: string; value: string; note?: string; trend?: number | null; tone?: "primary" | "success" | "warning" | "danger";
}) {
  const tones = { primary: "bg-primary-soft text-primary", success: "bg-success-soft text-success", warning: "bg-warning-soft text-warning", danger: "bg-danger-soft text-danger" };
  return (
    <Card className="p-5">
      <div className="flex items-start justify-between gap-3">
        <span className={cn("flex size-10 items-center justify-center rounded-lg", tones[tone])}>
          <Icon className="size-5" aria-hidden />
        </span>
        {trend !== undefined && trend !== null && (
          <span className={cn("flex items-center gap-0.5 text-xs font-medium", trend >= 0 ? "text-success" : "text-danger")}>
            {trend >= 0 ? <ArrowUpRight className="size-3.5" aria-hidden /> : <ArrowDownRight className="size-3.5" aria-hidden />}
            {Math.abs(trend).toFixed(1)}%
          </span>
        )}
      </div>
      <p className="mt-3 text-2xl font-semibold text-ink tabular-nums">{value}</p>
      <p className="text-sm text-muted">{label}</p>
      {note && <p className="mt-1 text-xs text-muted">{note}</p>}
    </Card>
  );
}

const money = (currency: string, value: number) => `${currency} ${compactNumber(value)}`.trim();

/* ---------- main ---------- */

export function BusinessInsights() {
  const { can } = useAuth();
  const canSales = can(Permission.SalesReportsView);
  const canSalesMoney = canSales && can(Permission.SalesReportsViewFinancials);
  const canBuy = can(Permission.PurchasingReportsView);
  const canBuyMoney = canBuy && can(Permission.PurchasingReportsViewCosts);
  const canPayables = canBuy && can(Permission.PurchasingReportsViewFinancials);
  const canAr = can(Permission.ReceivablesView);
  const canStock = can(Permission.InventoryView);
  const canReturns = can(Permission.CustomerReturnReportsView);

  const salesMonthly = useReport(canSales, "sales-monthly", "/sales/reports/monthly-sales", dateFilter);
  const byCustomer = useReport(canSalesMoney, "sales-customer", "/sales/reports/sales-by-customer", dateFilter);
  const byProduct = useReport(canSalesMoney, "sales-product", "/sales/reports/sales-by-product", dateFilter);
  const byChannel = useReport(canSalesMoney, "sales-channel", "/sales/reports/sales-by-channel", dateFilter);
  const salesPipeline = useQuery({
    queryKey: ["dashboard", "sales-pipeline"], enabled: canSales, staleTime: 60_000,
    queryFn: () => api.get<{ data: Record<string, number> }>("/sales/reports/dashboard").then((r) => r.data),
  });
  const buyMonthly = useReport(canBuy, "buy-monthly", "/purchasing/reports/monthly-purchases", dateFilter);
  const ageing = useReport(canPayables, "payables-ageing", "/purchasing/reports/payables-ageing");
  const buyPipeline = useQuery({
    queryKey: ["dashboard", "buy-pipeline"], enabled: canBuy, staleTime: 60_000,
    queryFn: () => api.get<{ data: Record<string, number> }>("/purchasing/reports/dashboard").then((r) => r.data),
  });
  const ar = useQuery({
    queryKey: ["dashboard", "ar"], enabled: canAr, staleTime: 60_000,
    queryFn: () => api.get<ApiItem<Record<string, unknown>>>("/accounts-receivable/dashboard").then((r) => r.data),
  });
  const stock = useQuery({
    queryKey: ["dashboard", "stock"], enabled: canStock, staleTime: 60_000,
    queryFn: () => api.get<ApiItem<InventorySummary>>("/inventory/summary").then((r) => r.data),
  });
  const returns = useReport(canReturns, "returns-monthly", "/customer-returns/reports/monthly-returns", dateFilter);

  const months = useMemo(() => monthKeys(), []);

  /* sales trend */
  const sales = useMemo(() => {
    const rows = salesMonthly.data?.data ?? [];
    const currency = dominantCurrency(rows, canSalesMoney ? "revenue" : "invoices");
    const mine = rows.filter((r) => String(r.currency_code ?? "") === currency);
    const points: Point[] = months.map((m) => {
      const row = mine.find((r) => r.month === m);
      return { label: monthLabel(m), values: { revenue: num(row?.revenue), invoices: num(row?.invoices) } };
    });
    return { currency, points };
  }, [salesMonthly.data, months, canSalesMoney]);

  const purchases = useMemo(() => {
    const rows = buyMonthly.data?.data ?? [];
    return months.map((m) => {
      const row = rows.find((r) => r.month === m);
      return { total: num(row?.total), orders: num(row?.order_count) };
    });
  }, [buyMonthly.data, months]);

  const thisMonth = sales.points[MONTHS - 1]?.values.revenue ?? 0;
  const lastMonth = sales.points[MONTHS - 2]?.values.revenue ?? 0;
  const trend = lastMonth > 0 ? ((thisMonth - lastMonth) / lastMonth) * 100 : null;

  /* top lists */
  const top = (rows: Row[] | undefined, label: string, value: string, n = 6) => {
    if (!rows) return [];
    const currency = dominantCurrency(rows, value);
    const totals = new Map<string, number>();
    for (const row of rows) {
      if (String(row.currency_code ?? "") !== currency) continue;
      const key = humanize(String(row[label] ?? "Unknown"));
      totals.set(key, (totals.get(key) ?? 0) + num(row[value]));
    }
    return [...totals.entries()].sort((a, b) => b[1] - a[1]).slice(0, n)
      .map(([name, v]) => ({ label: name, value: v, display: money(currency, v) }));
  };
  const customers = top(byCustomer.data?.data, "customer", "revenue");
  const products = top(byProduct.data?.data, "part_number", "revenue");
  const channels = top(byChannel.data?.data, "sales_channel", "revenue");

  /* receivables & payables */
  const arCurrency = "LKR";
  const arTotal = num(ar.data?.total_receivables);
  const arOverdue = num(ar.data?.overdue);
  const arSlices: Slice[] = [
    { label: "Current", value: Math.max(arTotal - arOverdue, 0), color: "var(--color-success)" },
    { label: "Overdue", value: arOverdue, color: "var(--color-danger)" },
  ];

  const ageingRows = ageing.data?.data ?? [];
  const ageingCurrency = dominantCurrency(ageingRows, "outstanding");
  const bucketTotal = (key: string) => ageingRows.filter((r) => String(r.currency_code ?? "") === ageingCurrency).reduce((s, r) => s + num(r[key]), 0);
  const ageingPoints: Point[] = [
    ["Current", "current_bucket"], ["1–30", "days_1_30"], ["31–60", "days_31_60"], ["61–90", "days_61_90"], ["90+", "days_over_90"],
  ].map(([label, key]) => ({ label: label!, values: { amount: bucketTotal(key!) } }));
  const payablesTotal = ageingPoints.reduce((s, p) => s + (p.values.amount ?? 0), 0);

  /* stock */
  const stockValue = stock.data?.total_value ? num(stock.data.total_value.amount) : null;
  const stockCurrency = stock.data?.total_value?.currency ?? "";
  const warehouses = (stock.data?.warehouses ?? [])
    .filter((w) => w.value)
    .map((w) => ({ label: `${w.code} · ${w.name}`, value: num(w.value?.amount), display: money(w.value?.currency ?? "", num(w.value?.amount)) }))
    .sort((a, b) => b.value - a.value);

  /* pipeline */
  const pipeline = (data: Record<string, number> | undefined, keys: Record<string, string>) =>
    data ? Object.entries(keys).map(([key, label]) => ({ label, value: num(data[key]) })) : [];
  const salesWork = pipeline(salesPipeline.data, {
    quotations_pending_approval: "Quotations to approve",
    orders_pending_approval: "Orders to approve",
    orders_ready_to_reserve: "Orders to reserve",
    orders_to_pick: "Orders to pick / dispatch",
    orders_late: "Late orders",
    invoices_draft: "Draft invoices",
  });
  const buyWork = pipeline(buyPipeline.data, {
    orders_pending_approval: "POs to approve",
    orders_open: "Open POs",
    receipts_awaiting_posting: "Receipts to post",
    invoices_pending_approval: "Invoices to approve",
    payments_awaiting_posting: "Payments to post",
    overdue_invoices: "Overdue payables",
  });

  const returnsPoints: Point[] = months.map((m) => {
    const row = returns.data?.data.find((r) => r.month === m);
    return { label: monthLabel(m), values: { returns: num(row?.returns), value: num(row?.returned_value) } };
  });

  const anything = canSales || canBuy || canAr || canStock || canReturns;
  if (!anything) return null;

  const salesHasData = sales.points.some((p) => (p.values.revenue ?? 0) > 0 || (p.values.invoices ?? 0) > 0);

  return (
    <div className="space-y-6">
      {/* KPI strip */}
      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        {canSalesMoney && (
          <Kpi icon={TrendingUp} label="Revenue this month" value={salesMonthly.isPending ? "…" : money(sales.currency, thisMonth)} trend={trend}
            note={`Last month ${money(sales.currency, lastMonth)}`} />
        )}
        {canSales && !canSalesMoney && (
          <Kpi icon={ReceiptText} label="Invoices this month" value={salesMonthly.isPending ? "…" : String(sales.points[MONTHS - 1]?.values.invoices ?? 0)} />
        )}
        {canAr && (
          <Kpi icon={Banknote} tone={arOverdue > 0 ? "warning" : "success"} label="Receivables outstanding"
            value={ar.isPending ? "…" : money(arCurrency, arTotal)}
            note={arTotal > 0 ? `${money(arCurrency, arOverdue)} overdue (${Math.round((arOverdue / arTotal) * 100)}%)` : "Nothing outstanding"} />
        )}
        {canPayables && (
          <Kpi icon={ShoppingCart} tone="warning" label="Payables outstanding"
            value={ageing.isPending ? "…" : money(ageingCurrency, payablesTotal)}
            note={`${money(ageingCurrency, payablesTotal - (ageingPoints[0]?.values.amount ?? 0))} past due`} />
        )}
        {canStock && stockValue !== null && (
          <Kpi icon={Boxes} tone="success" label="Stock value" value={money(stockCurrency, stockValue)} note={`${stock.data?.products_in_stock ?? 0} products in stock`} />
        )}
      </div>

      {/* Revenue + purchases */}
      {canSales && (
        <div className="grid gap-6 xl:grid-cols-2">
          <Panel title={canSalesMoney ? "Revenue trend" : "Invoices issued"} description={`Last ${MONTHS} months${sales.currency && canSalesMoney ? ` · ${sales.currency}` : ""}`}>
            <PanelState query={salesMonthly} empty={!salesHasData}>
              <LineChart
                label={canSalesMoney ? "Monthly revenue" : "Monthly invoices"}
                data={sales.points}
                series={[canSalesMoney ? { key: "revenue", label: "Revenue" } : { key: "invoices", label: "Invoices" }]}
              />
            </PanelState>
          </Panel>
          {canBuy ? (
            <Panel title={canBuyMoney ? "Purchases vs sales" : "Purchase orders"} description={`Last ${MONTHS} months`}>
              <PanelState query={buyMonthly} empty={!purchases.some((p) => p.total > 0 || p.orders > 0)}>
                {canBuyMoney && canSalesMoney ? (
                  <ColumnChart
                    label="Monthly purchases against sales"
                    data={sales.points.map((p, i) => ({ label: p.label, values: { sales: p.values.revenue ?? 0, purchases: purchases[i]?.total ?? 0 } }))}
                    series={[{ key: "sales", label: "Sales" }, { key: "purchases", label: "Purchases", color: "var(--color-warning)" }]}
                  />
                ) : (
                  <ColumnChart
                    label="Monthly purchase orders"
                    data={months.map((m, i) => ({ label: monthLabel(m), values: { orders: purchases[i]?.orders ?? 0 } }))}
                    series={[{ key: "orders", label: "Purchase orders" }]}
                  />
                )}
              </PanelState>
            </Panel>
          ) : (
            <Panel title="Work in progress" description="Sales documents waiting on someone">
              <PanelState query={salesPipeline} empty={salesWork.every((w) => w.value === 0)}>
                <HorizontalBars label="Sales pipeline" items={salesWork} format={(v) => String(v)} />
              </PanelState>
            </Panel>
          )}
        </div>
      )}

      {/* Cash: receivables + payables */}
      {(canAr || canPayables) && (
        <div className="grid gap-6 xl:grid-cols-2">
          {canAr && (
            <Panel title="Receivables" description="What customers owe and how much is late">
              <PanelState query={ar} empty={arTotal === 0}>
                <DonutChart label="Receivables current against overdue" slices={arSlices} format={(v) => money(arCurrency, v)}
                  centre={<><span className="text-xs text-muted">Total</span><span className="text-base font-semibold text-ink tabular-nums">{compactNumber(arTotal)}</span></>} />
                <dl className="mt-5 grid grid-cols-3 gap-3 border-t border-border pt-4 text-sm">
                  <div><dt className="text-muted">Today’s collections</dt><dd className="font-medium text-ink tabular-nums">{formatAmount(String((ar.data?.todays_collections as { amount?: string } | undefined)?.amount ?? "0"))}</dd></div>
                  <div><dt className="text-muted">Unpaid invoices</dt><dd className="font-medium text-ink tabular-nums">{num(ar.data?.unpaid_invoices)}</dd></div>
                  <div><dt className="text-muted">Part-paid invoices</dt><dd className="font-medium text-ink tabular-nums">{num(ar.data?.partially_paid_invoices)}</dd></div>
                </dl>
              </PanelState>
            </Panel>
          )}
          {canPayables && (
            <Panel title="Payables ageing" description={`Owed to suppliers by days past due${ageingCurrency ? ` · ${ageingCurrency}` : ""}`}>
              <PanelState query={ageing} empty={payablesTotal === 0}>
                <ColumnChart label="Payables by age bucket" data={ageingPoints}
                  series={[{ key: "amount", label: "Outstanding", color: "var(--color-warning)" }]} />
              </PanelState>
            </Panel>
          )}
        </div>
      )}

      {/* Who and what we sell */}
      {canSalesMoney && (
        <div className="grid gap-6 xl:grid-cols-3">
          <Panel title="Top customers" description={`Revenue, last ${MONTHS} months`}>
            <PanelState query={byCustomer} empty={customers.length === 0}><HorizontalBars label="Top customers by revenue" items={customers} /></PanelState>
          </Panel>
          <Panel title="Top products" description={`Revenue by part number, last ${MONTHS} months`}>
            <PanelState query={byProduct} empty={products.length === 0}><HorizontalBars label="Top products by revenue" items={products} /></PanelState>
          </Panel>
          <Panel title="Sales channels" description={`Revenue share, last ${MONTHS} months`}>
            <PanelState query={byChannel} empty={channels.length === 0}>
              <DonutChart label="Revenue by sales channel" slices={channels.map((c) => ({ label: c.label, value: c.value }))} />
            </PanelState>
          </Panel>
        </div>
      )}

      {/* Stock + operations */}
      {(canStock || canSales || canBuy) && (
        <div className="grid gap-6 xl:grid-cols-2">
          {canStock && warehouses.length > 0 && (
            <Panel title="Stock value by warehouse" description="At current cost">
              <HorizontalBars label="Stock value by warehouse" items={warehouses} />
            </Panel>
          )}
          {canSales && (canBuy || warehouses.length > 0) && (
            <Panel title="Work waiting" description="Documents needing action across sales and purchasing">
              <PanelState query={salesPipeline} empty={salesWork.every((w) => w.value === 0) && buyWork.every((w) => w.value === 0)}>
                <HorizontalBars label="Open work" format={(v) => String(v)}
                  items={[...salesWork, ...(canBuy ? buyWork : [])].filter((w) => w.value > 0).sort((a, b) => b.value - a.value).slice(0, 8)} />
              </PanelState>
            </Panel>
          )}
        </div>
      )}

      {canReturns && (
        <Panel title="Customer returns" description={`Returns per month, last ${MONTHS} months`}>
          <PanelState query={returns} empty={!returnsPoints.some((p) => (p.values.returns ?? 0) > 0)}>
            <ColumnChart label="Customer returns per month" data={returnsPoints}
              series={[{ key: "returns", label: "Returns", color: "var(--color-danger)" }]} format={(v) => String(Math.round(v))} />
          </PanelState>
        </Panel>
      )}
    </div>
  );
}
