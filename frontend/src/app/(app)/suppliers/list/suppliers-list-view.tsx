"use client";

import { useQuery } from "@tanstack/react-query";
import { Plus } from "lucide-react";
import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { RequirePermission } from "@/components/layout/require-permission";
import { SupplierStatusBadge, supplierStatusOptions, supplierTypeOptions } from "@/components/suppliers/supplier-status";
import { DataTable, SearchInput, TablePagination, type Column } from "@/components/tables/data-table";
import { Button } from "@/components/ui/button";
import { Input, Select } from "@/components/ui/form-controls";
import { Card, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiList, Supplier } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { toQuery, useListState } from "@/lib/hooks/use-list-state";
import { Permission } from "@/lib/permissions";

export function SuppliersListView() {
  const { can } = useAuth();
  const initialStatus = useSearchParams().get("status") ?? undefined;
  const list = useListState({ sort: "name", filter: initialStatus ? { status: initialStatus } : undefined });
  const canTerms = can(Permission.SuppliersViewTerms);

  const suppliers = useQuery({
    queryKey: ["suppliers", "list", list.params],
    queryFn: () => api.get<ApiList<Supplier>>("/suppliers", { query: toQuery(list.params) }),
    placeholderData: (previous) => previous,
  });

  const columns: Column<Supplier>[] = [
    { key: "code", header: "Code", sortKey: "code", cell: (s) => <span className="font-mono text-xs">{s.code}</span> },
    {
      key: "name",
      header: "Supplier",
      sortKey: "name",
      cell: (s) => (
        <div>
          <Link href={`/suppliers/${s.id}`} className="font-medium text-ink hover:text-primary hover:underline">{s.name}</Link>
          <p className="text-xs text-muted">{s.supplier_type_label}</p>
        </div>
      ),
    },
    { key: "country", header: "Country", sortKey: "country_code", cell: (s) => [s.city, s.country_code].filter(Boolean).join(", ") },
    {
      key: "contact",
      header: "Primary contact",
      cell: (s) => (s.primary_contact ? s.primary_contact.name : <span className="text-muted">None</span>),
    },
    { key: "status", header: "Status", sortKey: "status", cell: (s) => <SupplierStatusBadge status={s.status} /> },
  ];

  return (
    <RequirePermission anyOf={[Permission.SuppliersView]}>
      <PageHeader
        title="Suppliers"
        description="Search, filter and open supplier records."
        actions={
          can(Permission.SuppliersCreate) && (
            <Link href="/suppliers/create"><Button icon={<Plus className="size-4" />}>Register supplier</Button></Link>
          )
        }
      />
      <Card>
        <div className="flex flex-wrap items-center gap-3 border-b border-border p-4">
          <SearchInput value={list.search} onChange={list.setSearch} placeholder="Search code, name, registration number or contact" />
          <Select aria-label="Filter by status" className="w-48" value={list.filter.status ?? ""} onChange={(event) => list.setFilter("status", event.target.value)}>
            <option value="">All statuses</option>
            {supplierStatusOptions.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
          </Select>
          <Select aria-label="Filter by type" className="w-48" value={list.filter.supplier_type ?? ""} onChange={(event) => list.setFilter("supplier_type", event.target.value)}>
            <option value="">All types</option>
            {supplierTypeOptions.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
          </Select>
          <Select aria-label="Filter by locality" className="w-40" value={list.filter.locality ?? ""} onChange={(event) => list.setFilter("locality", event.target.value)}>
            <option value="">Local and foreign</option>
            <option value="local">Local</option>
            <option value="foreign">Foreign</option>
          </Select>
          <Input
            aria-label="Filter by country code"
            className="w-32 uppercase"
            maxLength={2}
            placeholder="Country"
            value={list.filter.country_code ?? ""}
            onChange={(event) => list.setFilter("country_code", event.target.value.toUpperCase())}
          />
          {canTerms && (
            <Select aria-label="Filter by payment terms" className="w-48" value={list.filter.payment_terms ?? ""} onChange={(event) => list.setFilter("payment_terms", event.target.value)}>
              <option value="">Any payment terms</option>
              <option value="credit">Credit</option>
              <option value="cash_before_delivery">Cash before delivery</option>
              <option value="cash_on_delivery">Cash on delivery</option>
              <option value="advance_payment">Advance payment</option>
              <option value="custom">Custom</option>
            </Select>
          )}
        </div>
        <DataTable
          columns={columns}
          rows={suppliers.data?.data}
          rowKey={(s) => s.id}
          isLoading={suppliers.isPending}
          error={suppliers.error}
          onRetry={() => suppliers.refetch()}
          sort={list.sort}
          onSortChange={list.setSort}
          emptyTitle="No suppliers found"
          emptyDescription="Change the search or filters, or register a supplier."
        />
        <TablePagination pagination={suppliers.data?.meta?.pagination} onPageChange={list.setPage} />
      </Card>
    </RequirePermission>
  );
}
