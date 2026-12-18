import type { ReactNode } from "react";
import { cn } from "@/lib/utils";

/** Label / value pairs for record detail screens (two columns from sm up). */
export function DetailList({ items, className }: { items: { label: string; value: ReactNode }[]; className?: string }) {
  return (
    <dl className={cn("grid gap-x-6 gap-y-4 p-5 sm:grid-cols-2", className)}>
      {items.map((item) => (
        <div key={item.label} className="min-w-0">
          <dt className="text-xs font-medium tracking-wide text-muted uppercase">{item.label}</dt>
          <dd className="mt-1 text-sm break-words text-ink">{item.value ?? "—"}</dd>
        </div>
      ))}
    </dl>
  );
}

export function orDash(value: string | null | undefined): string {
  return value && value.trim() !== "" ? value : "—";
}
