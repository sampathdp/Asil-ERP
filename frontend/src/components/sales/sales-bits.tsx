"use client";

import { useQuery } from "@tanstack/react-query";
import { Badge } from "@/components/ui/surface";
import { Select } from "@/components/ui/form-controls";
import { api } from "@/lib/api/client";
import type { CustomerOption } from "@/lib/sales-types";
import { formatMoney } from "@/lib/money";
import type { MoneyValue } from "@/lib/api/types";
import { humanize } from "@/lib/purchasing";
import { salesStatusTone } from "@/lib/sales";

export function SalesStatusBadge({ status, label }: { status: string; label?: string }) {
  return <Badge tone={salesStatusTone(status)}>{label ?? humanize(status)}</Badge>;
}

/** Money from the API; null means the user may not see prices. */
export function SalesMoney({ value }: { value: MoneyValue | null | undefined }) {
  return <span className="tabular-nums">{value ? formatMoney(value) : "—"}</span>;
}

/** Customers the user may serve (a representative sees only their own). */
export function useCustomers(search = "") {
  return useQuery({
    queryKey: ["sales", "customers", search],
    queryFn: () =>
      api.get<{ data: CustomerOption[] }>("/sales/customers", { query: { search, per_page: 50, sort: "shop_name" } }).then((r) => r.data),
    staleTime: 30_000,
  });
}

export function CustomerSelect({ value, onChange, disabled }: { value: string; onChange: (customer: CustomerOption | null) => void; disabled?: boolean }) {
  const customers = useCustomers();
  return (
    <Select
      aria-label="Customer"
      value={value}
      disabled={disabled}
      onChange={(event) => onChange(customers.data?.find((c) => c.id === event.target.value) ?? null)}
    >
      <option value="">{customers.isPending ? "Loading customers…" : "Select a customer"}</option>
      {customers.data?.map((c) => (
        <option key={c.id} value={c.id}>{c.code} · {c.shop_name}</option>
      ))}
    </Select>
  );
}
