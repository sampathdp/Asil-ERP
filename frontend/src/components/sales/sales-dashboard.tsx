"use client";

import { useQuery } from "@tanstack/react-query";
import Link from "next/link";
import { RequirePermission } from "@/components/layout/require-permission";
import { Card, PageHeader } from "@/components/ui/surface";
import { ErrorState, Spinner } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import { useAuth } from "@/lib/auth/auth-context";
import { Permission } from "@/lib/permissions";

const tiles: { key: string; label: string; href: string }[] = [
  { key: "quotations_pending_approval", label: "Quotations awaiting approval", href: "/sales/quotations?status=submitted" },
  { key: "quotations_awaiting_customer", label: "Quotations sent to customers", href: "/sales/quotations?status=sent" },
  { key: "orders_pending_approval", label: "Orders awaiting approval", href: "/sales/orders?status=submitted" },
  { key: "orders_ready_to_reserve", label: "Approved, not fully reserved", href: "/sales/orders?status=approved" },
  { key: "orders_to_pick", label: "Orders to pick or dispatch", href: "/sales/orders?status=reserved" },
  { key: "orders_late", label: "Orders past the required date", href: "/sales/orders" },
  { key: "dispatches_draft", label: "Draft dispatches", href: "/sales/dispatches?status=draft" },
  { key: "invoices_draft", label: "Draft invoices", href: "/sales/invoices?status=draft" },
  { key: "invoices_awaiting_receivables", label: "Invoices awaiting Accounts Receivable", href: "/sales/invoices?status=issued" },
];

/** Counts of sales work waiting for someone; no money figures here. */
export function SalesDashboard() {
  const { canAny } = useAuth();
  const canReports = canAny([Permission.SalesReportsView]);
  const summary = useQuery({
    queryKey: ["sales", "dashboard"],
    queryFn: () => api.get<{ data: Record<string, number> }>("/sales/reports/dashboard").then((r) => r.data),
    enabled: canReports,
  });

  return (
    <RequirePermission anyOf={[Permission.SalesQuotationsView, Permission.SalesOrdersView, Permission.SalesPickingView, Permission.SalesDispatchesView, Permission.SalesInvoicesView]}>
      <PageHeader title="Sales" description="Quotations, orders, picking, dispatch and invoicing." />
      {!canReports ? (
        <Card className="p-5 text-sm text-muted">Use the menu to open quotations, orders, pick lists, dispatches and invoices.</Card>
      ) : summary.isPending ? (
        <Spinner label="Loading summary" />
      ) : summary.error ? (
        <ErrorState error={summary.error} onRetry={() => summary.refetch()} />
      ) : (
        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
          {tiles.filter((t) => summary.data[t.key] !== undefined).map((t) => (
            <Link key={t.key} href={t.href}>
              <Card className="p-5 transition hover:border-primary">
                <p className="text-3xl font-semibold tabular-nums text-ink">{summary.data[t.key]}</p>
                <p className="mt-1 text-sm text-muted">{t.label}</p>
              </Card>
            </Link>
          ))}
        </div>
      )}
    </RequirePermission>
  );
}
