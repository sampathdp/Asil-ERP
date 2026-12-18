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
import type { ApiList, Customer } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { toQuery, useListState } from "@/lib/hooks/use-list-state";
import { useActiveRepresentativeOptions } from "@/lib/hooks/use-options";
import { formatMoney } from "@/lib/money";
import { Permission } from "@/lib/permissions";
import { CustomerFormDialog } from "./customer-form-dialog";

export function CustomersView() {
  const { can } = useAuth();
  const list = useListState({ sort: "shop_name" });
  const [creating, setCreating] = useState(false);
  const reps = useActiveRepresentativeOptions();

  const customers = useQuery({
    queryKey: ["customers", "list", list.params],
    queryFn: () => api.get<ApiList<Customer>>("/customers", { query: toQuery(list.params) }),
    placeholderData: (previous) => previous,
  });

  const columns: Column<Customer>[] = [
    { key: "code", header: "Code", sortKey: "code", cell: (c) => <span className="font-mono text-xs">{c.code}</span> },
    {
      key: "shop",
      header: "Shop",
      sortKey: "shop_name",
      cell: (c) => (
        <div>
          <Link href={`/customers/${c.id}`} className="font-medium text-ink hover:text-primary hover:underline">{c.shop_name}</Link>
          <p className="text-xs text-muted">{c.owner_name}</p>
        </div>
      ),
    },
    { key: "phone", header: "Phone", cell: (c) => c.phone },
    { key: "area", header: "Area", cell: (c) => [c.city, c.district].filter(Boolean).join(", ") || "—" },
    { key: "rep", header: "Representative", cell: (c) => c.sales_representative?.name ?? <span className="text-muted">Unassigned</span> },
    { key: "credit", header: "Credit limit", className: "text-right", cell: (c) => <span className="tabular-nums">{formatMoney(c.credit_limit)}</span> },
    { key: "status", header: "Status", cell: (c) => <ApprovalStatusBadge status={c.status} /> },
  ];

  return (
    <RequirePermission anyOf={[Permission.CustomersView]}>
      <PageHeader
        title="Customers"
        description="Shops, their representative, credit terms and approval status."
        actions={can(Permission.CustomersCreate) && <Button icon={<Plus className="size-4" />} onClick={() => setCreating(true)}>Register customer</Button>}
      />
      <Card>
        <div className="flex flex-wrap items-center gap-3 border-b border-border p-4">
          <SearchInput value={list.search} onChange={list.setSearch} placeholder="Search code, shop, owner, phone or BR" />
          <Select aria-label="Filter by status" className="w-48" value={list.filter.status ?? ""} onChange={(event) => list.setFilter("status", event.target.value)}>
            <option value="">All statuses</option>
            {approvalStatusOptions.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
          </Select>
          {can(Permission.SalesRepsView) && (
            <Select
              aria-label="Filter by representative"
              className="w-56"
              value={list.filter.sales_representative_id ?? ""}
              onChange={(event) => list.setFilter("sales_representative_id", event.target.value)}
            >
              <option value="">All representatives</option>
              <option value="none">Unassigned</option>
              {reps.data?.map((rep) => <option key={rep.id} value={rep.id}>{rep.name}</option>)}
            </Select>
          )}
        </div>
        <DataTable
          columns={columns}
          rows={customers.data?.data}
          rowKey={(c) => c.id}
          isLoading={customers.isPending}
          error={customers.error}
          onRetry={() => customers.refetch()}
          sort={list.sort}
          onSortChange={list.setSort}
          emptyTitle="No customers found"
        />
        <TablePagination pagination={customers.data?.meta?.pagination} onPageChange={list.setPage} />
      </Card>
      {creating && <CustomerFormDialog customer={null} onClose={() => setCreating(false)} />}
    </RequirePermission>
  );
}
