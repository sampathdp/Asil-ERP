"use client";

import { useQuery } from "@tanstack/react-query";
import { api } from "@/lib/api/client";
import type { ApiList, Branch, ProductCategory, Role, SalesRepresentative, UnitOfMeasure, Warehouse } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { Permission } from "@/lib/permissions";

/** Roles a user can be given (needs users.view). */
export function useRoleOptions(enabled = true) {
  return useQuery({
    queryKey: ["users", "role-options"],
    queryFn: () => api.get<ApiList<Role>>("/users/role-options").then((response) => response.data),
    enabled,
    staleTime: 5 * 60_000,
  });
}

/** Active branches for pickers; only loaded when the user may list branches. */
export function useBranchOptions() {
  const { can } = useAuth();
  return useQuery({
    queryKey: ["branches", "options"],
    queryFn: () =>
      api
        .get<ApiList<Branch>>("/branches", { query: { per_page: 100, sort: "name", filter: { is_active: "1" } } })
        .then((response) => response.data),
    enabled: can(Permission.BranchesView),
    staleTime: 5 * 60_000,
  });
}

/** Active sales representatives for pickers (needs sales_reps.view). */
export function useActiveRepresentativeOptions() {
  const { can } = useAuth();
  return useQuery({
    queryKey: ["sales-representatives", "options"],
    queryFn: () =>
      api
        .get<ApiList<SalesRepresentative>>("/sales-representatives", { query: { per_page: 100, sort: "name", filter: { status: "active" } } })
        .then((response) => response.data),
    enabled: can(Permission.SalesRepsView),
    staleTime: 60_000,
  });
}

/** Units of measure (needs products.view). */
export function useUnitOptions() {
  const { can } = useAuth();
  return useQuery({
    queryKey: ["units-of-measure", "list"],
    queryFn: () => api.get<ApiList<UnitOfMeasure>>("/units-of-measure").then((response) => response.data),
    enabled: can(Permission.ProductsView),
    staleTime: 5 * 60_000,
  });
}

/** Product categories for pickers (needs products.view). */
export function useCategoryOptions() {
  const { can } = useAuth();
  return useQuery({
    queryKey: ["product-categories", "options"],
    queryFn: () =>
      api.get<ApiList<ProductCategory>>("/product-categories", { query: { per_page: 100, sort: "name" } }).then((response) => response.data),
    enabled: can(Permission.ProductsView),
    staleTime: 60_000,
  });
}

/** Warehouses for pickers (needs warehouses.view). */
export function useWarehouseOptions() {
  const { can } = useAuth();
  return useQuery({
    queryKey: ["warehouses", "options"],
    queryFn: () => api.get<ApiList<Warehouse>>("/warehouses", { query: { per_page: 100, sort: "name" } }).then((response) => response.data),
    enabled: can(Permission.WarehousesView),
    staleTime: 60_000,
  });
}
