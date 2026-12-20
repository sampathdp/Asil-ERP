"use client";

import { useQuery } from "@tanstack/react-query";
import { RequirePermission } from "@/components/layout/require-permission";
import { Card, PageHeader } from "@/components/ui/surface";
import { ErrorState, Spinner } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import type { ApiItem, Supplier } from "@/lib/api/types";
import { Permission } from "@/lib/permissions";
import { SupplierForm } from "../../supplier-form";

export function SupplierEditView({ id }: { id: string }) {
  const supplier = useQuery({
    queryKey: ["suppliers", id],
    queryFn: () => api.get<ApiItem<Supplier>>(`/suppliers/${id}`).then((response) => response.data),
  });

  return (
    <RequirePermission anyOf={[Permission.SuppliersUpdate, Permission.SuppliersUpdateApproved]}>
      {supplier.isPending ? (
        <Spinner label="Loading supplier" />
      ) : supplier.isError ? (
        <Card><ErrorState error={supplier.error} onRetry={() => supplier.refetch()} /></Card>
      ) : (
        <>
          <PageHeader title={`Edit ${supplier.data.name}`} description={`${supplier.data.code} · Terms, contacts, documents and bank details are managed from the supplier page.`} />
          <SupplierForm supplier={supplier.data} />
        </>
      )}
    </RequirePermission>
  );
}
