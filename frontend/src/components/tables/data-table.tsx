"use client";

import { ArrowDown, ArrowUp, ChevronLeft, ChevronRight, Search } from "lucide-react";
import { useEffect, useState, type ReactNode } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/form-controls";
import { EmptyState, ErrorState, Skeleton } from "@/components/ui/states";
import type { Pagination } from "@/lib/api/types";
import { cn } from "@/lib/utils";

export interface Column<T> {
  key: string;
  header: string;
  cell: (row: T) => ReactNode;
  /** API sort name; makes the header clickable. */
  sortKey?: string;
  className?: string;
}

interface DataTableProps<T> {
  columns: Column<T>[];
  rows: T[] | undefined;
  rowKey: (row: T) => string;
  isLoading: boolean;
  error?: unknown;
  onRetry?: () => void;
  sort?: string;
  onSortChange?: (sort: string) => void;
  emptyTitle?: string;
  emptyDescription?: string;
}

export function DataTable<T>({
  columns,
  rows,
  rowKey,
  isLoading,
  error,
  onRetry,
  sort,
  onSortChange,
  emptyTitle = "Nothing here yet",
  emptyDescription,
}: DataTableProps<T>) {
  if (error) return <ErrorState error={error} onRetry={onRetry} />;

  const toggleSort = (key: string) => {
    if (!onSortChange) return;
    onSortChange(sort === key ? `-${key}` : key);
  };

  return (
    <div className="overflow-x-auto">
      <table className="w-full text-left text-sm">
        <thead className="border-b border-border bg-surface-muted text-xs font-medium tracking-wide text-muted uppercase">
          <tr>
            {columns.map((column) => {
              const active = column.sortKey && (sort === column.sortKey || sort === `-${column.sortKey}`);
              const descending = sort === `-${column.sortKey}`;
              return (
                <th
                  key={column.key}
                  scope="col"
                  className={cn("px-4 py-3 font-medium", column.className)}
                  aria-sort={active ? (descending ? "descending" : "ascending") : undefined}
                >
                  {column.sortKey && onSortChange ? (
                    <button
                      type="button"
                      onClick={() => toggleSort(column.sortKey!)}
                      className="inline-flex items-center gap-1 uppercase hover:text-ink"
                    >
                      {column.header}
                      {active && (descending ? <ArrowDown className="size-3" /> : <ArrowUp className="size-3" />)}
                    </button>
                  ) : (
                    column.header
                  )}
                </th>
              );
            })}
          </tr>
        </thead>
        <tbody className="divide-y divide-border">
          {isLoading &&
            Array.from({ length: 5 }).map((_, index) => (
              <tr key={`skeleton-${index}`}>
                {columns.map((column) => (
                  <td key={column.key} className="px-4 py-3.5">
                    <Skeleton className="h-4 w-3/4" />
                  </td>
                ))}
              </tr>
            ))}
          {!isLoading &&
            rows?.map((row) => (
              <tr key={rowKey(row)} className="hover:bg-surface-muted/60">
                {columns.map((column) => (
                  <td key={column.key} className={cn("px-4 py-3 align-middle text-ink-soft", column.className)}>
                    {column.cell(row)}
                  </td>
                ))}
              </tr>
            ))}
        </tbody>
      </table>
      {!isLoading && rows?.length === 0 && <EmptyState title={emptyTitle} description={emptyDescription} />}
    </div>
  );
}

export function TablePagination({ pagination, onPageChange }: { pagination?: Pagination; onPageChange: (page: number) => void }) {
  if (!pagination || (pagination.total ?? 0) === 0) return null;
  const lastPage = pagination.last_page ?? pagination.current_page;

  return (
    <div className="flex items-center justify-between gap-4 border-t border-border px-4 py-3 text-sm text-muted">
      <p>
        Showing <span className="font-medium text-ink">{pagination.from}</span>–
        <span className="font-medium text-ink">{pagination.to}</span> of{" "}
        <span className="font-medium text-ink">{pagination.total}</span>
      </p>
      <div className="flex items-center gap-2">
        <Button
          variant="secondary"
          size="sm"
          disabled={pagination.current_page <= 1}
          onClick={() => onPageChange(pagination.current_page - 1)}
          icon={<ChevronLeft className="size-4" />}
          aria-label="Previous page"
        />
        <span>
          Page {pagination.current_page} of {lastPage}
        </span>
        <Button
          variant="secondary"
          size="sm"
          disabled={pagination.current_page >= lastPage}
          onClick={() => onPageChange(pagination.current_page + 1)}
          icon={<ChevronRight className="size-4" />}
          aria-label="Next page"
        />
      </div>
    </div>
  );
}

/** Search box that reports its value after the user stops typing. */
export function SearchInput({ value, onChange, placeholder = "Search…" }: { value: string; onChange: (value: string) => void; placeholder?: string }) {
  const [draft, setDraft] = useState(value);

  useEffect(() => {
    if (draft === value) return;
    const timer = setTimeout(() => onChange(draft), 350);
    return () => clearTimeout(timer);
  }, [draft, value, onChange]);

  return (
    <div className="relative w-full max-w-xs">
      <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted" aria-hidden />
      <Input
        type="search"
        value={draft}
        onChange={(event) => setDraft(event.target.value)}
        placeholder={placeholder}
        aria-label={placeholder}
        className="pl-9"
      />
    </div>
  );
}
