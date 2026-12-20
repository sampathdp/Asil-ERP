"use client";

import { useQuery } from "@tanstack/react-query";
import Link from "next/link";
import { RequirePermission } from "@/components/layout/require-permission";
import { Card, PageHeader } from "@/components/ui/surface";
import { ErrorState, Spinner } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import { useAuth } from "@/lib/auth/auth-context";
import { Permission } from "@/lib/permissions";

const tiles: { key: string; label: string; href: string; financial?: boolean }[] = [
  { key: "orders_pending_approval", label: "Orders awaiting approval", href: "/purchasing/orders?status=pending_approval" },
  { key: "orders_open", label: "Open orders", href: "/purchasing/orders" },
  { key: "receipts_awaiting_posting", label: "Receipts awaiting posting", href: "/purchasing/receipts" },
  { key: "invoices_pending_approval", label: "Invoices awaiting approval", href: "/purchasing/invoices" },
  { key: "payments_awaiting_posting", label: "Payments awaiting posting", href: "/purchasing/payments" },
  { key: "credit_notes_pending_approval", label: "Credit notes awaiting approval", href: "/purchasing/credit-notes" },
  { key: "overdue_invoices", label: "Overdue invoices", href: "/purchasing/invoices", financial: true },
  { key: "uncleared_cheques", label: "Uncleared cheques", href: "/purchasing/payments", financial: true },
];

/** Counts of purchasing work waiting for someone; no money figures here. */
export function PurchasingDashboard() {
  const { canAny } = useAuth();
  const canReports = canAny([Permission.PurchasingReportsView]);
  const summary = useQuery({
    queryKey: ["purchasing", "dashboard"],
    queryFn: () => api.get<{ data: Record<string, number> }>("/purchasing/reports/dashboard").then((r) => r.data),
    enabled: canReports,
  });

  return (
    <RequirePermission
      anyOf={[Permission.PurchaseOrdersView, Permission.GoodsReceiptsView, Permission.SupplierInvoicesView, Permission.SupplierPaymentsView, Permission.SupplierCreditNotesView]}
    >
      <PageHeader title="Purchasing" description="Orders, receipts, supplier invoices, payments and credit notes." />
      {!canReports ? (
        <Card className="p-5 text-sm text-muted">Use the menu to open purchase orders, receipts, invoices, payments and credit notes.</Card>
      ) : summary.isPending ? (
        <Spinner label="Loading summary" />
      ) : summary.error ? (
        <ErrorState error={summary.error} onRetry={() => summary.refetch()} />
      ) : (
        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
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
