"use client";

import { useQuery } from "@tanstack/react-query";
import { useState } from "react";
import { DataTable, TablePagination, type Column } from "@/components/tables/data-table";
import { Input } from "@/components/ui/form-controls";
import { Card, CardHeader } from "@/components/ui/surface";
import { EmptyState } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import type { Pagination, Supplier, SupplierLedgerEntry } from "@/lib/api/types";
import { formatMoney } from "@/lib/money";
import { formatDate } from "@/lib/utils";

interface TransactionsResponse {
  data: SupplierLedgerEntry[];
  meta?: { pagination?: Pagination; available?: boolean; unavailable_reason?: string | null };
}

export function SupplierTransactionsPanel({ supplier }: { supplier: Supplier }) {
  const [page, setPage] = useState(1);
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const transactions = useQuery({
    queryKey: ["suppliers", supplier.id, "transactions", page, from, to],
    queryFn: () =>
      api.get<TransactionsResponse>(`/suppliers/${supplier.id}/account/transactions`, {
        query: { page, per_page: 25, from: from || undefined, to: to || undefined },
      }),
    placeholderData: (previous) => previous,
    retry: false,
  });

  const columns: Column<SupplierLedgerEntry>[] = [
    { key: "date", header: "Date", cell: (e) => formatDate(e.entry_date) },
    { key: "type", header: "Type", cell: (e) => e.entry_type_label },
    { key: "ref", header: "Reference", cell: (e) => e.source_reference ?? "—" },
    { key: "direction", header: "Direction", cell: (e) => (e.direction === "credit" ? "Credit" : "Debit") },
    { key: "amount", header: "Amount", className: "text-right", cell: (e) => <span className="tabular-nums">{formatMoney(e.amount)}</span> },
  ];

  const unavailable = transactions.data?.meta?.available === false;

  return (
    <Card>
      <CardHeader title="Transaction history" description="Posted account entries, newest first." />
      <div className="flex flex-wrap gap-3 border-b border-border p-4">
        <Input aria-label="From date" type="date" className="w-44" value={from} onChange={(event) => { setFrom(event.target.value); setPage(1); }} />
        <Input aria-label="To date" type="date" className="w-44" value={to} onChange={(event) => { setTo(event.target.value); setPage(1); }} />
      </div>
      {unavailable ? (
        <EmptyState
          title="Transactions not available yet"
          description={transactions.data?.meta?.unavailable_reason ?? "Nothing can be posted to supplier accounts until purchasing is available."}
        />
      ) : (
        <>
          <DataTable
            columns={columns}
            rows={transactions.data?.data}
            rowKey={(e) => e.id}
            isLoading={transactions.isPending}
            error={transactions.error}
            onRetry={() => transactions.refetch()}
            emptyTitle="No transactions"
          />
          <TablePagination pagination={transactions.data?.meta?.pagination} onPageChange={setPage} />
        </>
      )}
    </Card>
  );
}
