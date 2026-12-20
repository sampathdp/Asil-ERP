"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { useState } from "react";
import { useForm } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { paymentMethodOptions, paymentTermsOptions } from "@/components/suppliers/supplier-status";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Field, Input, Select, Textarea } from "@/components/ui/form-controls";
import { Badge, Card, CardHeader } from "@/components/ui/surface";
import { EmptyState, ErrorState, Spinner } from "@/components/ui/states";
import { api, newIdempotencyKey } from "@/lib/api/client";
import type { ApiItem, ApiList, Supplier, SupplierTerms } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { applyApiErrors, emptyToNull } from "@/lib/forms";
import { amountSchema } from "@/lib/master-data";
import { formatMoney } from "@/lib/money";
import { Permission } from "@/lib/permissions";
import { formatDate, formatDateTime } from "@/lib/utils";

const schema = z
  .object({
    payment_terms_type: z.enum(["cash_before_delivery", "cash_on_delivery", "credit", "advance_payment", "custom"]),
    currency_code: z.string().trim().toUpperCase().regex(/^[A-Z]{3}$/, "Three-letter currency code, e.g. LKR."),
    credit_period_days: z.string().regex(/^\d{0,3}$/, "Whole days (0-365)."),
    credit_limit: z.union([z.literal(""), amountSchema]),
    payment_due_days: z.string().regex(/^\d{0,3}$/, "Whole days (0-365)."),
    default_payment_method: z.string(),
    payment_instructions: z.string().max(1000),
    delivery_terms: z.string().max(1000),
    general_conditions: z.string().max(5000),
    effective_from: z.string(),
    reason: z.string().max(500),
  })
  .refine((v) => v.payment_terms_type !== "credit" || v.credit_period_days !== "", {
    message: "Enter the credit period for credit terms.",
    path: ["credit_period_days"],
  });
type Values = z.infer<typeof schema>;
const fields = [
  "payment_terms_type", "currency_code", "credit_period_days", "credit_limit", "payment_due_days", "default_payment_method",
  "payment_instructions", "delivery_terms", "general_conditions", "effective_from", "reason",
] as const;

export function SupplierTermsPanel({ supplier }: { supplier: Supplier }) {
  const { can } = useAuth();
  const [editing, setEditing] = useState(false);
  const history = useQuery({
    queryKey: ["suppliers", supplier.id, "terms"],
    queryFn: () => api.get<ApiList<SupplierTerms>>(`/suppliers/${supplier.id}/terms/history`, { query: { per_page: 50 } }),
  });
  const current = history.data?.data.find((row) => row.is_current) ?? null;
  const locked = supplier.status === "pending_approval";

  return (
    <>
      <Card>
        <CardHeader
          title="Commercial terms"
          description="Each change is a new effective-dated version; earlier versions are never altered."
          actions={
            can(Permission.SuppliersManageTerms) && (
              <Button size="sm" disabled={locked} title={locked ? "Locked while the supplier is pending approval." : undefined} onClick={() => setEditing(true)}>
                Change terms
              </Button>
            )
          }
        />
        {history.isPending ? (
          <Spinner label="Loading terms" />
        ) : history.error ? (
          <ErrorState error={history.error} onRetry={() => history.refetch()} />
        ) : history.data.data.length === 0 ? (
          <EmptyState title="No commercial terms yet" description="Terms are required before the supplier can be submitted for approval." />
        ) : (
          <ul className="divide-y divide-border">
            {history.data.data.map((terms) => (
              <li key={terms.id} className="space-y-1 px-5 py-4 text-sm">
                <div className="flex flex-wrap items-baseline justify-between gap-2">
                  <p className="font-medium text-ink">
                    {terms.payment_terms_label}
                    {terms.is_current && <Badge tone="success" className="ml-2">In force</Badge>}
                    {!terms.is_current && terms.id !== current?.id && new Date(terms.effective_from) > new Date() && <Badge tone="warning" className="ml-2">Scheduled</Badge>}
                  </p>
                  <p className="text-xs text-muted">From {formatDate(terms.effective_from)} · {terms.created_by?.name ?? "System"} · {formatDateTime(terms.created_at)}</p>
                </div>
                <p className="text-ink-soft">
                  Currency {terms.currency_code}
                  {terms.credit_period_days !== null && ` · ${terms.credit_period_days} credit days`}
                  {terms.credit_limit && ` · limit ${formatMoney(terms.credit_limit)}`}
                  {terms.payment_due_days !== null && ` · due in ${terms.payment_due_days} days`}
                  {terms.default_payment_method && ` · ${terms.default_payment_method.replace(/_/g, " ")}`}
                </p>
                {terms.change_reason && <p className="text-xs text-muted">Reason: {terms.change_reason}</p>}
              </li>
            ))}
          </ul>
        )}
      </Card>
      {editing && <TermsDialog supplier={supplier} current={current} onClose={() => setEditing(false)} />}
    </>
  );
}

function TermsDialog({ supplier, current, onClose }: { supplier: Supplier; current: SupplierTerms | null; onClose: () => void }) {
  const queryClient = useQueryClient();
  const [key] = useState(newIdempotencyKey);
  const reasonNeeded = supplier.status !== "draft" && supplier.status !== "rejected";
  const form = useForm<Values>({
    resolver: zodResolver(schema),
    defaultValues: {
      payment_terms_type: current?.payment_terms_type ?? "credit",
      currency_code: current?.currency_code ?? "LKR",
      credit_period_days: current?.credit_period_days?.toString() ?? "",
      credit_limit: current?.credit_limit?.amount ?? "",
      payment_due_days: current?.payment_due_days?.toString() ?? "",
      default_payment_method: current?.default_payment_method ?? "",
      payment_instructions: current?.payment_instructions ?? "",
      delivery_terms: current?.delivery_terms ?? "",
      general_conditions: current?.general_conditions ?? "",
      effective_from: "",
      reason: "",
    },
  });
  const { errors, isSubmitting } = form.formState;
  const type = form.watch("payment_terms_type");

  const submit = form.handleSubmit(async (values) => {
    if (reasonNeeded && values.reason.trim().length < 3) {
      form.setError("reason", { type: "validate", message: "Enter the reason for this change." });
      return;
    }
    try {
      const response = await api.put<ApiItem<SupplierTerms>>(
        `/suppliers/${supplier.id}/terms`,
        {
          payment_terms_type: values.payment_terms_type,
          currency_code: values.currency_code,
          credit_period_days: values.credit_period_days === "" ? null : Number(values.credit_period_days),
          credit_limit: emptyToNull(values.credit_limit),
          payment_due_days: values.payment_due_days === "" ? null : Number(values.payment_due_days),
          default_payment_method: emptyToNull(values.default_payment_method),
          payment_instructions: emptyToNull(values.payment_instructions),
          delivery_terms: emptyToNull(values.delivery_terms),
          general_conditions: emptyToNull(values.general_conditions),
          effective_from: emptyToNull(values.effective_from),
          reason: emptyToNull(values.reason),
        },
        { idempotencyKey: key },
      );
      toast.success(response.message ?? "Terms saved.");
      void queryClient.invalidateQueries({ queryKey: ["suppliers"] });
      onClose();
    } catch (error) {
      applyApiErrors(error, form.setError, fields);
    }
  });

  return (
    <Dialog
      open
      size="lg"
      onClose={onClose}
      title="Change commercial terms"
      description="Saved as a new version. Leave the start date empty to apply from today."
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" form="supplier-terms-form" loading={isSubmitting}>Save terms</Button>
        </>
      }
    >
      <form id="supplier-terms-form" onSubmit={submit} noValidate className="grid gap-4 sm:grid-cols-2">
        <Field label="Payment terms" required error={errors.payment_terms_type?.message}>
          {(props) => (
            <Select {...props} {...form.register("payment_terms_type")}>
              {paymentTermsOptions.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
            </Select>
          )}
        </Field>
        <Field label="Currency" required hint="ISO 4217. Locked once the supplier account has entries." error={errors.currency_code?.message}>
          {(props) => <Input {...props} maxLength={3} className="uppercase" {...form.register("currency_code")} />}
        </Field>
        {type === "credit" && (
          <>
            <Field label="Credit period (days)" required error={errors.credit_period_days?.message}>
              {(props) => <Input {...props} inputMode="numeric" {...form.register("credit_period_days")} />}
            </Field>
            <Field label="Credit limit" hint="Empty or 0 = no limit set." error={errors.credit_limit?.message}>
              {(props) => <Input {...props} inputMode="decimal" {...form.register("credit_limit")} />}
            </Field>
          </>
        )}
        <Field label="Payment due (days)" error={errors.payment_due_days?.message}>
          {(props) => <Input {...props} inputMode="numeric" {...form.register("payment_due_days")} />}
        </Field>
        <Field label="Default payment method" error={errors.default_payment_method?.message}>
          {(props) => (
            <Select {...props} {...form.register("default_payment_method")}>
              <option value="">Not set</option>
              {paymentMethodOptions.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
            </Select>
          )}
        </Field>
        <Field label="Effective from" error={errors.effective_from?.message}>
          {(props) => <Input {...props} type="date" {...form.register("effective_from")} />}
        </Field>
        <Field label="Payment instructions" error={errors.payment_instructions?.message}>
          {(props) => <Textarea {...props} rows={2} {...form.register("payment_instructions")} />}
        </Field>
        <Field label="Delivery terms" error={errors.delivery_terms?.message}>
          {(props) => <Textarea {...props} rows={2} {...form.register("delivery_terms")} />}
        </Field>
        <div className="sm:col-span-2">
          <Field label="Reason for change" required={reasonNeeded} error={errors.reason?.message}>
            {(props) => <Textarea {...props} rows={2} {...form.register("reason")} />}
          </Field>
        </div>
      </form>
    </Dialog>
  );
}
