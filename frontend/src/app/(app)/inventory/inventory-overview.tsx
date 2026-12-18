"use client";

import { useQuery } from "@tanstack/react-query";
import { ArrowLeftRight, Boxes, PackageCheck, SlidersHorizontal, Truck, Wallet, type LucideIcon } from "lucide-react";
import Link from "next/link";
import type { ReactNode } from "react";
import { RequirePermission } from "@/components/layout/require-permission";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { EmptyState, ErrorState, Skeleton } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import type { ApiItem, InventorySummary } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { formatMoney } from "@/lib/money";
import { Permission } from "@/lib/permissions";
import { formatDate, formatDateTime } from "@/lib/utils";

export function InventoryOverview() {
  return (
    <RequirePermission anyOf={[Permission.InventoryView]}>
      <OverviewContent />
    </RequirePermission>
  );
}

function OverviewContent() {
  const { can } = useAuth();
  const summary = useQuery({
    queryKey: ["inventory", "summary"],
    queryFn: () => api.get<ApiItem<InventorySummary>>("/inventory/summary").then((response) => response.data),
  });

  if (summary.isError) {
    return (
      <>
        <PageHeader title="Inventory" />
        <Card><ErrorState error={summary.error} onRetry={() => summary.refetch()} /></Card>
      </>
    );
  }

  const data = summary.data;
  const showCosts = can(Permission.InventoryViewCosts);
  const cards: { label: string; value: ReactNode; icon: LucideIcon; href: string; show: boolean }[] = data
    ? [
        { label: "Products in stock", value: data.products_in_stock, icon: Boxes, href: "/inventory/balances", show: true },
        { label: "Inventory value", value: formatMoney(data.total_value), icon: Wallet, href: "/inventory/reports", show: showCosts && data.total_value !== null },
        { label: "Adjustments awaiting approval", value: data.adjustments_awaiting_approval, icon: SlidersHorizontal, href: "/stock-adjustments", show: data.adjustments_awaiting_approval !== null },
        { label: "Transfers to approve", value: data.transfers_to_approve, icon: ArrowLeftRight, href: "/stock-transfers", show: data.transfers_to_approve !== null },
        { label: "Transfers to dispatch", value: data.transfers_to_dispatch, icon: Truck, href: "/stock-transfers", show: data.transfers_to_dispatch !== null },
        { label: "Transfers to receive", value: data.transfers_to_receive, icon: PackageCheck, href: "/stock-transfers", show: data.transfers_to_receive !== null },
      ]
    : [];

  return (
    <>
      <PageHeader title="Inventory" description="Stock on hand, value and work waiting in your warehouses." />
      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
        {summary.isPending
          ? Array.from({ length: 3 }).map((_, index) => <Skeleton key={index} className="h-24 rounded-card" />)
          : cards
              .filter((card) => card.show)
              .map((card) => (
                <Link key={card.label} href={card.href} className="group">
                  <Card className="flex items-center gap-4 p-5 transition-shadow group-hover:shadow-md">
                    <span className="flex size-11 shrink-0 items-center justify-center rounded-lg bg-primary-soft text-primary">
                      <card.icon className="size-5" aria-hidden />
                    </span>
                    <span className="min-w-0">
                      <span className="block truncate text-2xl font-semibold text-ink tabular-nums">{card.value}</span>
                      <span className="block text-sm text-muted">{card.label}</span>
                    </span>
                  </Card>
                </Link>
              ))}
      </div>

      {data && (
        <div className="mt-6 grid gap-6 lg:grid-cols-2">
          <Card>
            <CardHeader title="Warehouses" description="Products in stock and value per warehouse." />
            {data.warehouses.length === 0 ? (
              <EmptyState title="No warehouses in your scope" />
            ) : (
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead className="bg-surface-muted text-left text-xs text-muted">
                    <tr>
                      <th className="px-5 py-2 font-medium">Warehouse</th>
                      <th className="px-3 py-2 text-right font-medium">Products</th>
                      {showCosts && <th className="px-5 py-2 text-right font-medium">Value</th>}
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-border">
                    {data.warehouses.map((warehouse) => (
                      <tr key={warehouse.id}>
                        <td className="px-5 py-2">
                          <Link href={`/inventory/balances?warehouse=${warehouse.id}`} className="font-medium text-ink hover:text-primary hover:underline">
                            {warehouse.name}
                          </Link>
                          <span className="ml-1 text-xs text-muted">{warehouse.code}</span>
                        </td>
                        <td className="px-3 py-2 text-right tabular-nums">{warehouse.products_in_stock}</td>
                        {showCosts && <td className="px-5 py-2 text-right tabular-nums">{formatMoney(warehouse.value)}</td>}
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </Card>

          {can(Permission.InventoryViewLedger) && (
            <Card>
              <CardHeader
                title="Recent postings"
                actions={<Link href="/inventory/ledger" className="text-sm font-medium text-primary hover:underline">Stock ledger</Link>}
              />
              {data.recent_postings.length === 0 ? (
                <EmptyState title="Nothing posted yet" description="Posted opening stock, adjustments and transfers appear here." />
              ) : (
                <ul className="divide-y divide-border">
                  {data.recent_postings.map((posting) => (
                    <li key={posting.id} className="flex flex-wrap items-center justify-between gap-2 px-5 py-3 text-sm">
                      <span>
                        <Link href={`/inventory/postings/${posting.id}`} className="font-mono font-medium text-ink hover:text-primary hover:underline">
                          {posting.reference_number}
                        </Link>
                        <span className="text-muted"> · {posting.posting_type_label} · {posting.warehouse_code} · {formatDate(posting.transaction_date)}</span>
                      </span>
                      <time className="text-xs text-muted" dateTime={posting.posted_at}>{formatDateTime(posting.posted_at)}</time>
                    </li>
                  ))}
                </ul>
              )}
            </Card>
          )}
        </div>
      )}
    </>
  );
}
