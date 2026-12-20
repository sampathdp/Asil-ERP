"use client";

import { useQuery } from "@tanstack/react-query";
import Link from "next/link";
import { RequirePermission } from "@/components/layout/require-permission";
import { Card, PageHeader } from "@/components/ui/surface";
import { ErrorState, Spinner } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import type { ApiItem, Supplier } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { Permission } from "@/lib/permissions";
import { SupplierAccountPanel } from "../supplier-account-panel";
import { SupplierTransactionsPanel } from "../supplier-transactions-panel";

export function SupplierAccountScreen({ id }: { id: string }) {
  const { can } = useAuth();
  const supplier = useQuery({
    queryKey: ["suppliers", id],
    queryFn: () => api.get<ApiItem<Supplier>>(`/suppliers/${id}`).then((response) => response.data),
  });

  return (
    <RequirePermission anyOf={[Permission.SuppliersViewAccounts]}>
      {supplier.isPending ? (
        <Spinner label="Loading supplier" />
      ) : supplier.isError ? (
        <Card><ErrorState error={supplier.error} onRetry={() => supplier.refetch()} /></Card>
      ) : (
        <>
          <PageHeader
            title={`${supplier.data.name}: account`}
            description={supplier.data.code}
            actions={<Link href={`/suppliers/${id}`} className="text-sm text-primary hover:underline">Back to supplier</Link>}
          />
          <div className="space-y-6">
            <SupplierAccountPanel supplier={supplier.data} />
            {can(Permission.SuppliersViewTransactions) && <SupplierTransactionsPanel supplier={supplier.data} />}
          </div>
        </>
      )}
    </RequirePermission>
  );
}
