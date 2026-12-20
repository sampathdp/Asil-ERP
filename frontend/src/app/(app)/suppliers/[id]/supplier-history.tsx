"use client";

import { useQuery } from "@tanstack/react-query";
import { RecordHistory } from "@/components/master-data/record-history";
import { supplierStatusLabels } from "@/components/suppliers/supplier-status";
import { Card, CardHeader } from "@/components/ui/surface";
import { EmptyState, ErrorState, Spinner } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import type { ApiList, SupplierStatusHistoryEntry } from "@/lib/api/types";
import { formatDateTime, humanize } from "@/lib/utils";

/** Status changes: who submitted, approved, rejected or (de)activated, with the reason. */
export function SupplierApprovalHistory({ supplierId }: { supplierId: string }) {
  const history = useQuery({
    queryKey: ["suppliers", supplierId, "approval-history"],
    queryFn: () => api.get<ApiList<SupplierStatusHistoryEntry>>(`/suppliers/${supplierId}/approval-history`, { query: { per_page: 50 } }),
  });

  return (
    <Card>
      <CardHeader title="Approval history" description="Every status change, who made it and why." />
      {history.isPending ? (
        <Spinner label="Loading approval history" />
      ) : history.error ? (
        <ErrorState error={history.error} onRetry={() => history.refetch()} />
      ) : history.data.data.length === 0 ? (
        <EmptyState title="No status changes yet" />
      ) : (
        <ol className="divide-y divide-border">
          {history.data.data.map((entry) => (
            <li key={entry.id} className="px-5 py-3 text-sm">
              <div className="flex flex-wrap items-baseline justify-between gap-2">
                <p className="font-medium text-ink">
                  {humanize(entry.action)}
                  <span className="ml-2 font-normal text-muted">
                    {entry.from_status ? `${supplierStatusLabels[entry.from_status]} → ` : ""}
                    {supplierStatusLabels[entry.to_status]}
                  </span>
                </p>
                <p className="text-xs text-muted">{entry.performed_by?.name ?? "System"} · {formatDateTime(entry.created_at)}</p>
              </div>
              {entry.reason && <p className="mt-1 text-ink-soft">Reason: {entry.reason}</p>}
            </li>
          ))}
        </ol>
      )}
    </Card>
  );
}

export function SupplierAuditHistory({ supplierId }: { supplierId: string }) {
  return <RecordHistory path={`/suppliers/${supplierId}/history`} queryKey={["suppliers", supplierId]} />;
}
