"use client";

import { useQuery } from "@tanstack/react-query";
import { useState } from "react";
import { TablePagination } from "@/components/tables/data-table";
import { Card, CardHeader } from "@/components/ui/surface";
import { EmptyState, ErrorState, Spinner } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import type { ApiList, RecordHistoryEntry } from "@/lib/api/types";
import { formatDateTime, humanize } from "@/lib/utils";

function describe(value: unknown): string {
  if (value === null || value === undefined || value === "") return "—";
  if (typeof value === "object") return JSON.stringify(value);
  return String(value);
}

/** Change history of one record, from GET {path} (newest first). */
export function RecordHistory({ path, queryKey }: { path: string; queryKey: readonly unknown[] }) {
  const [page, setPage] = useState(1);
  const history = useQuery({
    queryKey: [...queryKey, "history", page],
    queryFn: () => api.get<ApiList<RecordHistoryEntry>>(path, { query: { page, per_page: 10 } }),
    placeholderData: (previous) => previous,
  });

  return (
    <Card>
      <CardHeader title="History" description="Every change, who made it and why." />
      {history.isPending ? (
        <Spinner label="Loading history" />
      ) : history.error ? (
        <ErrorState error={history.error} onRetry={() => history.refetch()} />
      ) : history.data.data.length === 0 ? (
        <EmptyState title="No changes recorded yet" />
      ) : (
        <ol className="divide-y divide-border">
          {history.data.data.map((entry) => {
            const changed = Object.keys({ ...(entry.new_values ?? {}), ...(entry.old_values ?? {}) });
            const reason = (entry.metadata as Record<string, unknown> | null)?.reason;
            return (
              <li key={entry.id} className="px-5 py-3 text-sm">
                <div className="flex flex-wrap items-baseline justify-between gap-2">
                  <p className="font-medium text-ink">{humanize(entry.event.split(".").slice(1).join(" ") || entry.event)}</p>
                  <p className="text-xs text-muted">
                    {entry.actor?.name ?? "System"} · {formatDateTime(entry.created_at)}
                  </p>
                </div>
                {typeof reason === "string" && <p className="mt-1 text-ink-soft">Reason: {reason}</p>}
                {changed.length > 0 && (
                  <ul className="mt-1 space-y-0.5 text-xs text-muted">
                    {changed.slice(0, 8).map((key) => (
                      <li key={key}>
                        <span className="font-medium text-ink-soft">{humanize(key)}</span>:{" "}
                        {entry.old_values && key in entry.old_values ? `${describe((entry.old_values as Record<string, unknown>)[key])} → ` : ""}
                        {describe((entry.new_values as Record<string, unknown> | null)?.[key])}
                      </li>
                    ))}
                  </ul>
                )}
              </li>
            );
          })}
        </ol>
      )}
      <TablePagination pagination={history.data?.meta?.pagination} onPageChange={setPage} />
    </Card>
  );
}
