"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { Plus } from "lucide-react";
import { useState } from "react";
import { useForm } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { ActiveBadge } from "@/components/master-data/status";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Field, Input } from "@/components/ui/form-controls";
import { Badge, Card, CardHeader } from "@/components/ui/surface";
import { EmptyState, ErrorState, Spinner } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import type { ApiItem, ApiList, Supplier, SupplierBankAccount } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { applyApiErrors, emptyToNull } from "@/lib/forms";
import { Permission } from "@/lib/permissions";
import { useSupplierPost } from "./use-supplier-mutation";

const schema = z.object({
  account_name: z.string().trim().min(1, "Enter the account name.").max(150),
  bank_name: z.string().trim().min(1, "Enter the bank name.").max(150),
  branch_name: z.string().trim().max(150),
  account_number: z.string().trim().regex(/^[A-Za-z0-9\-\s]{4,50}$/, "4-50 letters, digits, spaces or dashes."),
  swift_code: z.string().trim(),
  iban: z.string().trim().max(34),
  currency_code: z.string().trim().toUpperCase(),
  is_default: z.boolean(),
});
type Values = z.infer<typeof schema>;
const fields = ["account_name", "bank_name", "branch_name", "account_number", "swift_code", "iban", "currency_code"] as const;

/** Bank details; the whole panel needs suppliers.view_bank_details, and the API masks numbers otherwise. */
export function SupplierBankPanel({ supplier }: { supplier: Supplier }) {
  const { can } = useAuth();
  const canManage = can(Permission.SuppliersManageBankDetails);
  const [editing, setEditing] = useState<SupplierBankAccount | "new" | null>(null);
  const base = `/suppliers/${supplier.id}/bank-accounts`;
  const accounts = useQuery({
    queryKey: ["suppliers", supplier.id, "bank-accounts"],
    queryFn: () => api.get<ApiList<SupplierBankAccount>>(base, { query: { per_page: 50 } }),
  });
  const action = useSupplierPost();

  return (
    <Card>
      <CardHeader
        title="Bank accounts"
        description="Account numbers are stored encrypted and masked on screen."
        actions={canManage && <Button size="sm" icon={<Plus className="size-4" />} onClick={() => setEditing("new")}>Add account</Button>}
      />
      {accounts.isPending ? (
        <Spinner label="Loading bank accounts" />
      ) : accounts.error ? (
        <ErrorState error={accounts.error} onRetry={() => accounts.refetch()} />
      ) : accounts.data.data.length === 0 ? (
        <EmptyState title="No bank accounts" />
      ) : (
        <ul className="divide-y divide-border">
          {accounts.data.data.map((account) => (
            <li key={account.id} className="flex flex-wrap items-center justify-between gap-3 px-5 py-3 text-sm">
              <div>
                <p className="font-medium text-ink">
                  {account.bank_name} · {account.account_name}
                  {account.is_default && <Badge tone="primary" className="ml-2">Default</Badge>} <ActiveBadge active={account.is_active} />
                </p>
                <p className="font-mono text-xs text-ink-soft">{account.account_number_masked}{account.currency_code ? ` · ${account.currency_code}` : ""}</p>
              </div>
              {canManage && (
                <div className="flex gap-2">
                  {account.is_active && !account.is_default && (
                    <Button size="sm" variant="secondary" loading={action.isPending} onClick={() => action.mutate({ path: `${base}/${account.id}/default` })}>Make default</Button>
                  )}
                  <Button size="sm" variant="secondary" onClick={() => setEditing(account)}>Edit</Button>
                  <Button size="sm" variant="ghost" loading={action.isPending} onClick={() => action.mutate({ path: `${base}/${account.id}/${account.is_active ? "deactivate" : "activate"}` })}>
                    {account.is_active ? "Deactivate" : "Activate"}
                  </Button>
                </div>
              )}
            </li>
          ))}
        </ul>
      )}
      {editing && <BankDialog supplierId={supplier.id} account={editing === "new" ? null : editing} onClose={() => setEditing(null)} />}
    </Card>
  );
}

function BankDialog({ supplierId, account, onClose }: { supplierId: string; account: SupplierBankAccount | null; onClose: () => void }) {
  const queryClient = useQueryClient();
  const form = useForm<Values>({
    resolver: zodResolver(schema),
    defaultValues: {
      account_name: account?.account_name ?? "",
      bank_name: account?.bank_name ?? "",
      branch_name: account?.branch_name ?? "",
      account_number: account?.account_number ?? "",
      swift_code: account?.swift_code ?? "",
      iban: account?.iban ?? "",
      currency_code: account?.currency_code ?? "",
      is_default: account?.is_default ?? false,
    },
  });
  const { errors, isSubmitting } = form.formState;

  const submit = form.handleSubmit(async (values) => {
    const body = {
      account_name: values.account_name,
      bank_name: values.bank_name,
      branch_name: emptyToNull(values.branch_name),
      account_number: values.account_number,
      swift_code: emptyToNull(values.swift_code),
      iban: emptyToNull(values.iban),
      currency_code: emptyToNull(values.currency_code),
      is_default: values.is_default,
    };
    try {
      const path = `/suppliers/${supplierId}/bank-accounts`;
      const response = account
        ? await api.put<ApiItem<SupplierBankAccount>>(`${path}/${account.id}`, body)
        : await api.post<ApiItem<SupplierBankAccount>>(path, body);
      toast.success(response.message ?? "Saved.");
      void queryClient.invalidateQueries({ queryKey: ["suppliers"] });
      onClose();
    } catch (error) {
      applyApiErrors(error, form.setError, fields);
    }
  });

  return (
    <Dialog
      open
      onClose={onClose}
      title={account ? "Edit bank account" : "Add bank account"}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" form="supplier-bank-form" loading={isSubmitting}>Save</Button>
        </>
      }
    >
      <form id="supplier-bank-form" onSubmit={submit} noValidate className="grid gap-4 sm:grid-cols-2">
        <Field label="Account name" required error={errors.account_name?.message}>{(props) => <Input {...props} {...form.register("account_name")} />}</Field>
        <Field label="Bank name" required error={errors.bank_name?.message}>{(props) => <Input {...props} {...form.register("bank_name")} />}</Field>
        <Field label="Branch" error={errors.branch_name?.message}>{(props) => <Input {...props} {...form.register("branch_name")} />}</Field>
        <Field label="Account number" required error={errors.account_number?.message}>{(props) => <Input {...props} autoComplete="off" {...form.register("account_number")} />}</Field>
        <Field label="SWIFT / BIC" error={errors.swift_code?.message}>{(props) => <Input {...props} className="uppercase" {...form.register("swift_code")} />}</Field>
        <Field label="IBAN" error={errors.iban?.message}>{(props) => <Input {...props} className="uppercase" {...form.register("iban")} />}</Field>
        <Field label="Currency" error={errors.currency_code?.message}>{(props) => <Input {...props} maxLength={3} className="uppercase" {...form.register("currency_code")} />}</Field>
        <label className="flex items-center gap-2 self-end text-sm text-ink-soft">
          <input type="checkbox" className="size-4" {...form.register("is_default")} /> Default account
        </label>
      </form>
    </Dialog>
  );
}
