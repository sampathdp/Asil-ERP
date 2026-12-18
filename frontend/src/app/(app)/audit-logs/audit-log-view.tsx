"use client";

import { useQuery } from "@tanstack/react-query";
import { Eye } from "lucide-react";
import { useState } from "react";
import { RequirePermission } from "@/components/layout/require-permission";
import { DataTable, SearchInput, TablePagination, type Column } from "@/components/tables/data-table";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Input, Select } from "@/components/ui/form-controls";
import { Badge, Card, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiList, AuditLog } from "@/lib/api/types";
import { toQuery, useListState } from "@/lib/hooks/use-list-state";
import { Permission } from "@/lib/permissions";
import { formatDateTime, humanize } from "@/lib/utils";

const modules = ["identity", "access_control", "organization", "system", "files"];

export function AuditLogView() {
  const list = useListState({ sort: "-created_at", perPage: 50 });
  const [selected, setSelected] = useState<AuditLog | null>(null);

  const logs = useQuery({
    queryKey: ["audit-logs", list.params],
    queryFn: () => api.get<ApiList<AuditLog>>("/audit-logs", { query: toQuery(list.params) }),
    placeholderData: (previous) => previous,
  });

  const columns: Column<AuditLog>[] = [
    {
      key: "created_at",
      header: "When",
      sortKey: "created_at",
      cell: (log) => <time dateTime={log.created_at} className="whitespace-nowrap">{formatDateTime(log.created_at)}</time>,
    },
    { key: "event", header: "Event", cell: (log) => <span className="font-medium text-ink">{humanize(log.event)}</span> },
    { key: "module", header: "Module", cell: (log) => <Badge>{humanize(log.module)}</Badge> },
    { key: "actor", header: "By", cell: (log) => log.actor?.name ?? <span className="text-muted">System</span> },
    { key: "ip", header: "IP address", cell: (log) => <span className="font-mono text-xs">{log.ip_address ?? "—"}</span> },
    {
      key: "actions",
      header: "",
      className: "text-right",
      cell: (log) => <Button variant="ghost" size="sm" icon={<Eye className="size-4" />} onClick={() => setSelected(log)} aria-label="View details" />,
    },
  ];

  return (
    <RequirePermission anyOf={[Permission.AuditView]}>
      <PageHeader title="Audit log" description="Permanent record of security-relevant and business changes. Entries cannot be edited or deleted." />
      <Card>
        <div className="flex flex-wrap items-center gap-3 border-b border-border p-4">
          <SearchInput value={list.search} onChange={list.setSearch} placeholder="Search event or request ID" />
          <Select aria-label="Filter by module" className="w-44" value={list.filter.module ?? ""} onChange={(event) => list.setFilter("module", event.target.value)}>
            <option value="">All modules</option>
            {modules.map((module) => <option key={module} value={module}>{humanize(module)}</option>)}
          </Select>
          <label className="flex items-center gap-2 text-sm text-muted">
            From
            <Input type="date" className="w-40" value={list.filter.from ?? ""} onChange={(event) => list.setFilter("from", event.target.value)} />
          </label>
          <label className="flex items-center gap-2 text-sm text-muted">
            To
            <Input type="date" className="w-40" value={list.filter.to ?? ""} onChange={(event) => list.setFilter("to", event.target.value)} />
          </label>
        </div>
        <DataTable
          columns={columns}
          rows={logs.data?.data}
          rowKey={(log) => log.id}
          isLoading={logs.isPending}
          error={logs.error}
          onRetry={() => logs.refetch()}
          sort={list.sort}
          onSortChange={list.setSort}
          emptyTitle="No audit entries match"
        />
        <TablePagination pagination={logs.data?.meta?.pagination} onPageChange={list.setPage} />
      </Card>
      {selected && <AuditDetail log={selected} onClose={() => setSelected(null)} />}
    </RequirePermission>
  );
}

function AuditDetail({ log, onClose }: { log: AuditLog; onClose: () => void }) {
  const keys = Array.from(new Set([...Object.keys(log.old_values ?? {}), ...Object.keys(log.new_values ?? {})]));
  const show = (value: unknown) => (value === undefined ? "—" : typeof value === "string" ? value : JSON.stringify(value));

  return (
    <Dialog open onClose={onClose} size="lg" title={humanize(log.event)} description={formatDateTime(log.created_at)}>
      <dl className="grid grid-cols-[max-content_1fr] gap-x-6 gap-y-2 text-sm">
        <dt className="text-muted">Performed by</dt>
        <dd>{log.actor?.name ?? "System"}</dd>
        <dt className="text-muted">Subject</dt>
        <dd className="font-mono text-xs">{log.subject ? `${log.subject.type ?? "?"} ${log.subject.id ?? ""}` : "—"}</dd>
        <dt className="text-muted">IP address</dt>
        <dd className="font-mono text-xs">{log.ip_address ?? "—"}</dd>
        <dt className="text-muted">Request ID</dt>
        <dd className="font-mono text-xs break-all">{log.correlation_id ?? "—"}</dd>
        <dt className="text-muted">Device</dt>
        <dd className="text-xs break-all text-muted">{log.user_agent ?? "—"}</dd>
      </dl>

      {keys.length > 0 && (
        <table className="mt-5 w-full text-left text-sm">
          <thead className="border-b border-border text-xs text-muted uppercase">
            <tr><th className="py-2 pr-3">Field</th><th className="py-2 pr-3">Before</th><th className="py-2">After</th></tr>
          </thead>
          <tbody className="divide-y divide-border">
            {keys.map((key) => (
              <tr key={key}>
                <td className="py-2 pr-3 font-medium">{humanize(key)}</td>
                <td className="py-2 pr-3 font-mono text-xs break-all text-danger">{show(log.old_values?.[key])}</td>
                <td className="py-2 font-mono text-xs break-all text-success">{show(log.new_values?.[key])}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}

      {log.metadata && Object.keys(log.metadata).length > 0 && (
        <pre className="mt-5 overflow-x-auto rounded-control bg-surface-muted p-3 text-xs">{JSON.stringify(log.metadata, null, 2)}</pre>
      )}
    </Dialog>
  );
}
