"use client";

import { useQuery } from "@tanstack/react-query";
import { Badge } from "@/components/ui/surface";
import { cloneElement, type ReactElement } from "react";
import { Field, Select } from "@/components/ui/form-controls";
import { api } from "@/lib/api/client";
import type { ApiList, MoneyValue, Supplier } from "@/lib/api/types";
import { formatMoney } from "@/lib/money";
import { humanize, statusTone } from "@/lib/purchasing";

export function StatusBadge({ status, label }: { status: string; label?: string }) {
  return <Badge tone={statusTone(status)}>{label ?? humanize(status)}</Badge>;
}

/** Money from the API; a null value means the user may not see prices. */
export function MoneyText({ value }: { value: MoneyValue | null | undefined }) {
  return <span className="tabular-nums">{formatMoney(value)}</span>;
}

/** Field wrapper for a single control element: passes the generated id and aria props to it. */
export function LField({
  children,
  ...props
}: {
  label: string;
  error?: string;
  hint?: string;
  required?: boolean;
  className?: string;
  children: ReactElement<{ id?: string }>;
}) {
  return <Field {...props}>{(control) => cloneElement(children, control)}</Field>;
}

/** Active suppliers for a picker (first 100 by name). */
export function SupplierSelect({
  id,
  value,
  onChange,
  disabled,
  error,
}: {
  id?: string;
  value: string;
  onChange: (id: string) => void;
  disabled?: boolean;
  error?: string;
}) {
  const suppliers = useQuery({
    queryKey: ["suppliers", "active-options"],
    queryFn: () =>
      api.get<ApiList<Supplier>>("/suppliers", { query: { per_page: 100, sort: "name", filter: { status: "active" } } }).then((r) => r.data),
    staleTime: 60_000,
  });
  return (
    <div>
      <Select id={id} aria-label="Supplier" value={value} disabled={disabled} onChange={(event) => onChange(event.target.value)}>
        <option value="">{suppliers.isPending ? "Loading suppliers…" : "Select a supplier"}</option>
        {suppliers.data?.map((s) => (
          <option key={s.id} value={s.id}>{s.code} · {s.name}</option>
        ))}
      </Select>
      {error && <p className="mt-1 text-xs text-danger" role="alert">{error}</p>}
    </div>
  );
}
