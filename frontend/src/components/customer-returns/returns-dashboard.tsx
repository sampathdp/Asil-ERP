"use client";

import { useQuery } from "@tanstack/react-query";
import Link from "next/link";
import { RequirePermission } from "@/components/layout/require-permission";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import { useAuth } from "@/lib/auth/auth-context";
import { Permission } from "@/lib/permissions";

export const returnTiles: { key: string; label: string; href: string }[] = [
  { key: "returns_draft", label: "Draft returns", href: "/customer-returns/returns?status=draft" },
  { key: "returns_pending_approval", label: "Awaiting approval", href: "/customer-returns/returns?status=submitted" },
  { key: "returns_awaiting_receipt", label: "Approved, goods not yet received", href: "/customer-returns/returns?status=approved" },
  { key: "returns_awaiting_inspection", label: "Awaiting inspection", href: "/customer-returns/returns?status=received" },
  { key: "returns_awaiting_disposal", label: "Inspected, awaiting posting to stock", href: "/customer-returns/returns?status=inspected" },
  { key: "returns_uncredited", label: "Completed, not fully credited", href: "/customer-returns/returns?status=completed" },
  { key: "credit_notes_draft", label: "Draft credit notes", href: "/customer-returns/credit-notes?status=draft" },
  { key: "credit_notes_awaiting_receivables", label: "Credit notes awaiting Accounts Receivable", href: "/customer-returns/credit-notes?status=issued" },
];

/** Counts of return work waiting for someone; no money figures here. */
export function ReturnsDashboard() {
  const { canAny } = useAuth();
  const canReports = canAny([Permission.CustomerReturnReportsView]);
  const summary = useQuery({
    queryKey: ["customer-returns", "dashboard"],
    queryFn: () => api.get<{ data: Record<string, number> }>("/customer-returns/reports/dashboard").then((r) => r.data),
    enabled: canReports,
  });

  return (
    <RequirePermission anyOf={[Permission.CustomerReturnsView, Permission.CustomerCreditNotesView]}>
      <PageHeader title="Customer returns" description="Returns, inspection, stock disposition and credit notes." />
      {!canReports ? (
        <Card className="p-5 text-sm text-muted">Use the menu to open returns and credit notes.</Card>
      ) : summary.isPending ? (
        <Spinner label="Loading summary" />
      ) : summary.error ? (
        <ErrorState error={summary.error} onRetry={() => summary.refetch()} />
      ) : (
        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
          {returnTiles.filter((t) => summary.data[t.key] !== undefined).map((t) => (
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
