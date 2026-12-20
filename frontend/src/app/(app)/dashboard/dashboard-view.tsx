"use client";

import { useQuery } from "@tanstack/react-query";
import { Building2, ShieldCheck, UserCheck, UserX, type LucideIcon } from "lucide-react";
import Link from "next/link";
import { BusinessInsights } from "@/components/dashboard/business-insights";
import { RequirePermission } from "@/components/layout/require-permission";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { EmptyState, ErrorState, Skeleton } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import type { ApiItem } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { Permission } from "@/lib/permissions";
import { formatDateTime, humanize } from "@/lib/utils";

interface DashboardSummary {
  cards: Partial<Record<"active_users" | "inactive_users" | "active_branches" | "roles", number>>;
  recent_activity: { id: string; event: string; module: string; actor: string | null; created_at: string }[] | null;
}

const cardDefinitions: { key: keyof DashboardSummary["cards"]; label: string; icon: LucideIcon; href: string }[] = [
  { key: "active_users", label: "Active users", icon: UserCheck, href: "/users" },
  { key: "inactive_users", label: "Inactive users", icon: UserX, href: "/users" },
  { key: "active_branches", label: "Active branches", icon: Building2, href: "/branches" },
  { key: "roles", label: "Roles", icon: ShieldCheck, href: "/roles" },
];

export function DashboardView() {
  const { user } = useAuth();
  const summary = useQuery({
    queryKey: ["dashboard", "summary"],
    queryFn: () => api.get<ApiItem<DashboardSummary>>("/dashboard/summary").then((response) => response.data),
  });

  return (
    <RequirePermission anyOf={[Permission.DashboardView]}>
      <PageHeader title={`Welcome, ${user?.name.split(" ")[0] ?? ""}`} description={user?.organization.name} />

      <div className="mb-8"><BusinessInsights /></div>

      <h2 className="mb-3 text-sm font-semibold tracking-wide text-muted uppercase">Administration</h2>
      {summary.isError ? (
        <Card><ErrorState error={summary.error} onRetry={() => summary.refetch()} /></Card>
      ) : (
        <>
          <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            {summary.isPending
              ? Array.from({ length: 4 }).map((_, index) => <Skeleton key={index} className="h-24 rounded-card" />)
              : cardDefinitions
                  .filter((card) => summary.data.cards[card.key] !== undefined)
                  .map((card) => (
                    <Link key={card.key} href={card.href} className="group">
                      <Card className="flex items-center gap-4 p-5 transition-shadow group-hover:shadow-md">
                        <span className="flex size-11 items-center justify-center rounded-lg bg-primary-soft text-primary">
                          <card.icon className="size-5" aria-hidden />
                        </span>
                        <span>
                          <span className="block text-2xl font-semibold text-ink tabular-nums">{summary.data.cards[card.key]}</span>
                          <span className="block text-sm text-muted">{card.label}</span>
                        </span>
                      </Card>
                    </Link>
                  ))}
          </div>

          {summary.data?.recent_activity && (
            <Card className="mt-6">
              <CardHeader
                title="Recent activity"
                description="Latest changes recorded in the audit log."
                actions={<Link href="/audit-logs" className="text-sm font-medium text-primary hover:underline">View all</Link>}
              />
              {summary.data.recent_activity.length === 0 ? (
                <EmptyState title="No activity yet" />
              ) : (
                <ul className="divide-y divide-border">
                  {summary.data.recent_activity.map((entry) => (
                    <li key={entry.id} className="flex flex-wrap items-center justify-between gap-2 px-5 py-3 text-sm">
                      <span>
                        <span className="font-medium text-ink">{humanize(entry.event)}</span>
                        <span className="text-muted"> · {entry.actor ?? "System"}</span>
                      </span>
                      <time className="text-xs text-muted" dateTime={entry.created_at}>{formatDateTime(entry.created_at)}</time>
                    </li>
                  ))}
                </ul>
              )}
            </Card>
          )}
        </>
      )}
    </RequirePermission>
  );
}
