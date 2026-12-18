"use client";

import { useQuery } from "@tanstack/react-query";
import { Plus } from "lucide-react";
import Link from "next/link";
import { useState } from "react";
import { RequirePermission } from "@/components/layout/require-permission";
import { ApprovalStatusBadge, approvalStatusOptions } from "@/components/master-data/status";
import { DataTable, SearchInput, TablePagination, type Column } from "@/components/tables/data-table";
import { Button } from "@/components/ui/button";
import { Select } from "@/components/ui/form-controls";
import { Card, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiList, SalesRepresentative } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { toQuery, useListState } from "@/lib/hooks/use-list-state";
import { Permission } from "@/lib/permissions";
import { SalesRepresentativeFormDialog } from "./sales-representative-form-dialog";

export function SalesRepresentativesView() {
  const { can } = useAuth();
  const list = useListState({ sort: "name" });
  const [creating, setCreating] = useState(false);

  const reps = useQuery({
    queryKey: ["sales-representatives", "list", list.params],
    queryFn: () => api.get<ApiList<SalesRepresentative>>("/sales-representatives", { query: toQuery(list.params) }),
    placeholderData: (previous) => previous,
  });

  const columns: Column<SalesRepresentative>[] = [
    { key: "code", header: "Code", sortKey: "code", cell: (rep) => <span className="font-mono text-xs">{rep.code}</span> },
    {
      key: "name",
      header: "Name",
      sortKey: "name",
      cell: (rep) => (
        <Link href={`/sales-representatives/${rep.id}`} className="font-medium text-ink hover:text-primary hover:underline">
          {rep.name}
        </Link>
      ),
    },
    { key: "nic", header: "NIC", cell: (rep) => <span className="font-mono text-xs">{rep.nic_number}</span> },
    { key: "phone", header: "Phone", cell: (rep) => rep.phone },
    { key: "district", header: "District", cell: (rep) => rep.district ?? "—" },
    { key: "status", header: "Status", cell: (rep) => <ApprovalStatusBadge status={rep.status} /> },
  ];

  return (
    <RequirePermission anyOf={[Permission.SalesRepsView]}>
      <PageHeader
        title="Sales representatives"
        description="Field representatives, their approval and activation status."
        actions={can(Permission.SalesRepsCreate) && <Button icon={<Plus className="size-4" />} onClick={() => setCreating(true)}>Register representative</Button>}
      />
      <Card>
        <div className="flex flex-wrap items-center gap-3 border-b border-border p-4">
          <SearchInput value={list.search} onChange={list.setSearch} placeholder="Search code, name, NIC or phone" />
          <Select aria-label="Filter by status" className="w-48" value={list.filter.status ?? ""} onChange={(event) => list.setFilter("status", event.target.value)}>
            <option value="">All statuses</option>
            {approvalStatusOptions.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
          </Select>
        </div>
        <DataTable
          columns={columns}
          rows={reps.data?.data}
          rowKey={(rep) => rep.id}
          isLoading={reps.isPending}
          error={reps.error}
          onRetry={() => reps.refetch()}
          sort={list.sort}
          onSortChange={list.setSort}
          emptyTitle="No sales representatives found"
        />
        <TablePagination pagination={reps.data?.meta?.pagination} onPageChange={list.setPage} />
      </Card>
      {creating && <SalesRepresentativeFormDialog representative={null} onClose={() => setCreating(false)} />}
    </RequirePermission>
  );
}
