"use client";

import { useQuery } from "@tanstack/react-query";
import { CheckCircle2, Clock, Globe2, PauseCircle, Plus, Truck, XCircle, type LucideIcon } from "lucide-react";
import Link from "next/link";
import type { ReactNode } from "react";
import { RequirePermission } from "@/components/layout/require-permission";
import { supplierStatusLabels } from "@/components/suppliers/supplier-status";
import { Button } from "@/components/ui/button";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { EmptyState, ErrorState, Skeleton } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import type { ApiItem, SupplierStatus, SupplierSummary } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { Permission } from "@/lib/permissions";
import { humanize } from "@/lib/utils";

export function SuppliersDashboard() {
  return (
    <RequirePermission anyOf={[Permission.SuppliersView]}>
      <DashboardContent />
    </RequirePermission>
  );
}

function DashboardContent() {
  const { can } = useAuth();
  const canReport = can(Permission.SuppliersViewReports);
  const summary = useQuery({
    queryKey: ["suppliers", "summary"],
    queryFn: () => api.get<ApiItem<SupplierSummary>>("/suppliers/summary").then((response) => response.data),
    enabled: canReport,
  });

  const actions = (
    <div className="flex gap-2">
      <Link href="/suppliers/list"><Button variant="secondary">All suppliers</Button></Link>
      {can(Permission.SuppliersCreate) && (
        <Link href="/suppliers/create"><Button icon={<Plus className="size-4" />}>Register supplier</Button></Link>
      )}
    </div>
  );

  if (!canReport) {
    return (
      <>
        <PageHeader title="Suppliers" description="Registration, approval and commercial terms of the businesses you buy from." actions={actions} />
        <Card>
          <EmptyState title="Supplier statistics are not available to you" description="You can still browse and open suppliers from the list." />
        </Card>
      </>
    );
  }

  if (summary.isError) {
    return (
      <>
        <PageHeader title="Suppliers" actions={actions} />
        <Card><ErrorState error={summary.error} onRetry={() => summary.refetch()} /></Card>
      </>
    );
  }

  const data = summary.data;
  const cards: { label: string; value: ReactNode; icon: LucideIcon; href: string; show: boolean }[] = data
    ? [
        { label: "Total suppliers", value: data.total, icon: Truck, href: "/suppliers/list", show: true },
        { label: "Active", value: data.active, icon: CheckCircle2, href: "/suppliers/list?status=active", show: true },
        { label: "Awaiting approval", value: data.pending_approval, icon: Clock, href: "/suppliers/list?status=pending_approval", show: true },
        { label: "Rejected", value: data.rejected, icon: XCircle, href: "/suppliers/list?status=rejected", show: true },
        { label: "Inactive", value: data.inactive, icon: PauseCircle, href: "/suppliers/list?status=inactive", show: true },
        { label: "Local / foreign", value: `${data.local} / ${data.foreign}`, icon: Globe2, href: "/suppliers/list", show: true },
        { label: "Credit suppliers", value: data.credit_suppliers, icon: Truck, href: "/suppliers/list", show: data.credit_suppliers !== null },
      ]
    : [];

  return (
    <>
      <PageHeader title="Suppliers" description="Registration, approval and commercial terms of the businesses you buy from." actions={actions} />
      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        {summary.isPending
          ? Array.from({ length: 4 }).map((_, index) => <Skeleton key={index} className="h-24 rounded-card" />)
          : cards
              .filter((card) => card.show)
              .map((card) => (
                <Link key={card.label} href={card.href} className="block">
                  <Card className="flex items-center gap-4 p-5 transition-colors hover:bg-surface-muted">
                    <card.icon className="size-6 text-primary" aria-hidden />
                    <div>
                      <p className="text-2xl font-semibold tabular-nums text-ink">{card.value}</p>
                      <p className="text-sm text-muted">{card.label}</p>
                    </div>
                  </Card>
                </Link>
              ))}
      </div>
      {data && (
        <div className="mt-6 grid gap-6 lg:grid-cols-3">
          <Breakdown title="By status" rows={Object.entries(data.by_status).map(([key, total]) => ({ key, label: supplierStatusLabels[key as SupplierStatus] ?? humanize(key), total }))} />
          <Breakdown title="By type" rows={Object.entries(data.by_type).map(([key, total]) => ({ key, label: humanize(key), total }))} />
          <Breakdown title="By country" rows={data.by_country.map((row) => ({ key: row.country_code, label: row.country_code, total: row.total }))} />
        </div>
      )}
    </>
  );
}

function Breakdown({ title, rows }: { title: string; rows: { key: string; label: string; total: number }[] }) {
  return (
    <Card>
      <CardHeader title={title} />
      {rows.length === 0 ? (
        <EmptyState title="No suppliers yet" />
      ) : (
        <ul className="divide-y divide-border">
          {rows.map((row) => (
            <li key={row.key} className="flex items-center justify-between px-5 py-2.5 text-sm">
              <span className="text-ink-soft">{row.label}</span>
              <span className="font-medium tabular-nums text-ink">{row.total}</span>
            </li>
          ))}
        </ul>
      )}
    </Card>
  );
}
