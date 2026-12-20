"use client";

import { useQuery } from "@tanstack/react-query";
import { Plus } from "lucide-react";
import Link from "next/link";
import { RequirePermission } from "@/components/layout/require-permission";
import { Amount, StatusBadge } from "@/components/imports/imports-bits";
import { Button } from "@/components/ui/button";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import { useAuth } from "@/lib/auth/auth-context";
import { humanize } from "@/lib/imports";
import type { ApiItem } from "@/lib/api/types";
import type { ImportsDashboard } from "@/lib/imports-types";
import { Permission } from "@/lib/permissions";

const tiles: { key: keyof ImportsDashboard; label: string; href: string }[] = [
  { key: "draft", label: "Draft shipments", href: "/imports/shipments?status=draft" },
  { key: "pending_approval", label: "Awaiting approval", href: "/imports/shipments?status=pending_approval" },
  { key: "in_transit", label: "In transit", href: "/imports/shipments?status=in_transit" },
  { key: "arrived", label: "Arrived", href: "/imports/shipments?status=arrived" },
  { key: "pending_customs", label: "Pending customs", href: "/imports/shipments?status=customs_processing" },
  { key: "customs_cleared", label: "Customs cleared", href: "/imports/shipments?status=customs_cleared" },
  { key: "partially_received", label: "Partially received", href: "/imports/shipments?status=partially_received" },
  { key: "pending_landed_cost_reviews", label: "Landed costs to review", href: "/imports/landed-costs?status=pending_review" },
  { key: "unposted_landed_cost", label: "Landed costs not yet posted", href: "/imports/landed-costs" },
];

/** Shipment counts by stage, upcoming arrivals and (with financial permission) charges by group. */
export function ImportsDashboardView() {
  const { can } = useAuth();
  const summary = useQuery({
    queryKey: ["imports", "dashboard"],
    queryFn: () => api.get<ApiItem<ImportsDashboard>>("/imports/dashboard").then((r) => r.data),
  });

  return (
    <RequirePermission anyOf={[Permission.ImportShipmentsView]}>
      <PageHeader
        title="Imports"
        description="Shipments, import charges and landed cost."
        actions={can(Permission.ImportShipmentsCreate) && <Link href="/imports/shipments/create"><Button icon={<Plus className="size-4" />}>New shipment</Button></Link>}
      />
      {summary.isPending ? (
        <Spinner label="Loading summary" />
      ) : summary.error ? (
        <ErrorState error={summary.error} onRetry={() => summary.refetch()} />
      ) : (
        <div className="space-y-6">
          <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            {tiles.filter((t) => summary.data[t.key] !== undefined).map((t) => (
              <Link key={t.key} href={t.href}>
                <Card className="p-5 transition hover:border-primary">
                  <p className="text-3xl font-semibold tabular-nums text-ink">{String(summary.data[t.key])}</p>
                  <p className="mt-1 text-sm text-muted">{t.label}</p>
                </Card>
              </Link>
            ))}
          </div>
          <div className="grid gap-6 lg:grid-cols-2">
            <Card>
              <CardHeader title="Expected arrivals" description="Booked and in-transit shipments by ETA." />
              {summary.data.arrivals.length === 0 ? (
                <p className="px-5 py-4 text-sm text-muted">No shipments on the way.</p>
              ) : (
                <ul className="divide-y divide-border text-sm">
                  {summary.data.arrivals.map((a) => (
                    <li key={a.id} className="flex items-center justify-between px-5 py-2">
                      <Link href={`/imports/shipments/${a.id}`} className="hover:text-primary"><span className="font-mono text-xs">{a.number}</span> {a.supplier}</Link>
                      <span className={a.is_overdue ? "font-medium text-danger" : "text-muted"}>{a.estimated_arrival_date}{a.is_overdue && " · overdue"}</span>
                    </li>
                  ))}
                </ul>
              )}
            </Card>
            <Card>
              <CardHeader title="Recently updated" />
              {summary.data.recent.length === 0 ? (
                <p className="px-5 py-4 text-sm text-muted">No shipments yet.</p>
              ) : (
                <ul className="divide-y divide-border text-sm">
                  {summary.data.recent.map((r) => (
                    <li key={r.id} className="flex items-center justify-between px-5 py-2">
                      <Link href={`/imports/shipments/${r.id}`} className="hover:text-primary"><span className="font-mono text-xs">{r.number}</span> {r.name}</Link>
                      <StatusBadge status={r.status} />
                    </li>
                  ))}
                </ul>
              )}
            </Card>
          </div>
          {summary.data.cost_overview && (
            <Card>
              <CardHeader title="Charges by group" description="Active charges in base currency. Estimated amounts are not official assessments." />
              <table className="w-full text-sm">
                <thead className="border-b border-border text-left text-xs uppercase text-muted">
                  <tr><th className="px-5 py-2">Group</th><th className="px-5 py-2 text-right">Charges</th><th className="px-5 py-2 text-right">Amount</th><th className="px-5 py-2 text-right">Of which estimated</th></tr>
                </thead>
                <tbody className="divide-y divide-border">
                  {summary.data.cost_overview.map((c) => (
                    <tr key={c.cost_group}>
                      <td className="px-5 py-2">{humanize(c.cost_group)}</td>
                      <td className="px-5 py-2 text-right tabular-nums">{c.charges}</td>
                      <td className="px-5 py-2 text-right"><Amount value={c.base_amount} /></td>
                      <td className="px-5 py-2 text-right"><Amount value={c.estimated_amount} /></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </Card>
          )}
        </div>
      )}
    </RequirePermission>
  );
}
