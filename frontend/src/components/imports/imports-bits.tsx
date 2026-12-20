"use client";

import { cloneElement, type ReactElement } from "react";
import { Field } from "@/components/ui/form-controls";
import { Badge } from "@/components/ui/surface";
import { humanize, importTone } from "@/lib/imports";
import { formatAmount } from "@/lib/money";

export function StatusBadge({ status, label }: { status: string; label?: string }) {
  return <Badge tone={importTone(status)}>{label ?? humanize(status)}</Badge>;
}

/** A base-currency decimal string; null means the user may not see financials. */
export function Amount({ value }: { value: string | null | undefined }) {
  if (value === null || value === undefined) return <span className="text-muted" title="You do not have permission to view financials">—</span>;
  return <span className="tabular-nums">{formatAmount(value)}</span>;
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

/** Shows API validation errors (field -> first message) in one list. */
export function ErrorSummary({ errors }: { errors: Record<string, string[]> }) {
  const entries = Object.entries(errors);
  if (entries.length === 0) return null;
  return (
    <ul className="rounded-control border border-danger/30 bg-danger-soft p-3 text-sm text-danger" role="alert">
      {entries.map(([field, messages]) => <li key={field}>{messages[0]}</li>)}
    </ul>
  );
}
