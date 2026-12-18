"use client";

import { useCallback, useMemo, useState } from "react";
import type { ListParams } from "@/lib/api/types";

/** Page / search / sort / filter state for a server-paginated list. */
export function useListState(defaults: { sort?: string; perPage?: number; filter?: Record<string, string> } = {}) {
  const [page, setPage] = useState(1);
  const [search, setSearchState] = useState("");
  const [sort, setSortState] = useState(defaults.sort);
  const [filter, setFilterState] = useState<Record<string, string | undefined>>(() => ({ ...defaults.filter }));

  const setSearch = useCallback((value: string) => {
    setSearchState(value);
    setPage(1);
  }, []);
  const setSort = useCallback((value: string) => {
    setSortState(value);
    setPage(1);
  }, []);
  const setFilter = useCallback((key: string, value: string | undefined) => {
    setFilterState((current) => ({ ...current, [key]: value || undefined }));
    setPage(1);
  }, []);

  const params = useMemo<ListParams>(
    () => ({ page, per_page: defaults.perPage ?? 25, search: search || undefined, sort, filter }),
    [page, search, sort, filter, defaults.perPage],
  );

  return { params, page, setPage, search, setSearch, sort, setSort, filter, setFilter };
}

/** ListParams as the API client's query object. */
export function toQuery(params: ListParams) {
  return {
    page: params.page,
    per_page: params.per_page,
    search: params.search,
    sort: params.sort,
    filter: params.filter,
  };
}
