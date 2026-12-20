"use client";

import { useQuery } from "@tanstack/react-query";
import { DetailList, orDash } from "@/components/master-data/detail-list";
import { Card, CardHeader } from "@/components/ui/surface";
import { EmptyState, ErrorState, Spinner } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import type { ApiItem, Supplier, SupplierAccount, SupplierBalance } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { formatMoney } from "@/lib/money";
import { Permission } from "@/lib/permissions";

/**
 * Supplier account and payables balance. When nothing can be posted yet the API
 * says so and returns no amounts; this shows "not available", never a made-up zero.
 */
export function SupplierAccountPanel({ supplier }: { supplier: Supplier }) {
  const { can } = useAuth();
  const account = useQuery({
    queryKey: ["suppliers", supplier.id, "account"],
    queryFn: () => api.get<ApiItem<SupplierAccount>>(`/suppliers/${supplier.id}/account`).then((response) => response.data),
    retry: false,
  });
  const showBalance = can(Permission.SuppliersViewBalances);
  const balance = useQuery({
    queryKey: ["suppliers", supplier.id, "account", "balance"],
    queryFn: () => api.get<ApiItem<SupplierBalance>>(`/suppliers/${supplier.id}/account/balance`).then((response) => response.data),
    enabled: showBalance && account.isSuccess,
  });

  if (account.isPending) return <Spinner label="Loading supplier account" />;
  if (account.isError) {
    return (
      <Card>
        <CardHeader title="Supplier account" />
        <EmptyState title="No supplier account yet" description="The account is created when the supplier is approved." />
      </Card>
    );
  }

  const data = account.data;
  return (
    <>
      <Card>
        <CardHeader title="Supplier account" description="Payables sub-ledger. Entries are posted by purchasing documents, never typed in by hand." />
        <DetailList
          items={[
            { label: "Account reference", value: data.account_reference },
            { label: "Status", value: data.status_label },
            { label: "Currency", value: data.currency_code },
            { label: "Internal notes", value: orDash(data.internal_notes) },
          ]}
        />
      </Card>
      {showBalance && (
        <Card>
          <CardHeader title="Balance" />
          {balance.isPending ? (
            <Spinner label="Loading balance" />
          ) : balance.error ? (
            <ErrorState error={balance.error} onRetry={() => balance.refetch()} />
          ) : !balance.data.available ? (
            <EmptyState title="Balance not available yet" description={balance.data.unavailable_reason ?? "No transactions can be posted to this account yet."} />
          ) : (
            <DetailList
              items={[
                { label: "Balance owed to supplier", value: formatMoney(balance.data.balance) },
                { label: "Outstanding payable", value: formatMoney(balance.data.outstanding_payable) },
                { label: "Credit limit", value: balance.data.credit_limit ? formatMoney(balance.data.credit_limit) : "—" },
                {
                  label: "Outstanding invoices",
                  value: balance.data.outstanding_invoices.available ? `${balance.data.outstanding_invoices.items.length}` : "Not available yet",
                },
              ]}
            />
          )}
        </Card>
      )}
    </>
  );
}
