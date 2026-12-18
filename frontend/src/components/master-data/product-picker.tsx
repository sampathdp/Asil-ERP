"use client";

import { useQuery } from "@tanstack/react-query";
import { X } from "lucide-react";
import { useState } from "react";
import { SearchInput } from "@/components/tables/data-table";
import { Button } from "@/components/ui/button";
import { Spinner } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import type { ApiList, Product } from "@/lib/api/types";

/** What a picker needs to show the chosen product. */
export interface PickedProduct {
  id: string;
  part_number: string;
  description: string;
  unit_code: string;
  allows_decimal: boolean;
}

/** Searches active products by part number, description or barcode and picks one. */
export function ProductPicker({
  value,
  onChange,
  error,
  disabled,
}: {
  value: PickedProduct | null;
  onChange: (product: PickedProduct | null) => void;
  error?: string;
  disabled?: boolean;
}) {
  const [search, setSearch] = useState("");
  const results = useQuery({
    queryKey: ["products", "picker", search],
    queryFn: () =>
      api
        .get<ApiList<Product>>("/products", { query: { search, per_page: 8, sort: "part_number", filter: { is_active: "1" } } })
        .then((response) => response.data),
    enabled: value === null && search.trim().length >= 2,
    staleTime: 30_000,
  });

  if (value) {
    return (
      <div className="flex items-center justify-between gap-3 rounded-control border border-border-strong px-3 py-2">
        <div className="min-w-0">
          <p className="font-mono text-sm font-medium">{value.part_number}</p>
          <p className="truncate text-xs text-muted">{value.description} · {value.unit_code}</p>
        </div>
        {!disabled && (
          <Button variant="ghost" size="sm" icon={<X className="size-4" />} onClick={() => onChange(null)} aria-label="Choose another product" />
        )}
      </div>
    );
  }

  return (
    <div className="space-y-2">
      <SearchInput value={search} onChange={setSearch} placeholder="Search part number, description or barcode" />
      {error && <p className="text-xs text-danger" role="alert">{error}</p>}
      {search.trim().length >= 2 && (
        <div className="rounded-control border border-border">
          {results.isPending ? (
            <Spinner label="Searching products" />
          ) : results.error ? (
            <p className="px-3 py-2 text-sm text-danger">Search failed. Try again.</p>
          ) : results.data.length === 0 ? (
            <p className="px-3 py-2 text-sm text-muted">No active products match.</p>
          ) : (
            <ul className="max-h-60 divide-y divide-border overflow-y-auto">
              {results.data.map((product) => (
                <li key={product.id}>
                  <button
                    type="button"
                    className="w-full px-3 py-2 text-left hover:bg-surface-muted focus:bg-surface-muted focus:outline-none"
                    onClick={() =>
                      onChange({
                        id: product.id,
                        part_number: product.part_number,
                        description: product.description,
                        unit_code: product.unit?.code ?? "",
                        allows_decimal: product.unit?.allows_decimal ?? false,
                      })
                    }
                  >
                    <span className="font-mono text-sm font-medium">{product.part_number}</span>
                    <span className="ml-2 text-sm text-ink-soft">{product.description}</span>
                  </button>
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
    </div>
  );
}
