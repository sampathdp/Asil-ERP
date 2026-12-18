"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useQueryClient } from "@tanstack/react-query";
import { useForm } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Field, Input, Select } from "@/components/ui/form-controls";
import { api } from "@/lib/api/client";
import type { ApiItem, Customer } from "@/lib/api/types";
import { applyApiErrors, emptyToNull } from "@/lib/forms";
import { useActiveRepresentativeOptions } from "@/lib/hooks/use-options";
import { amountSchema } from "@/lib/master-data";
import { roundAmount } from "@/lib/money";

const reason = z.string().trim().min(3, "Enter a reason (at least 3 characters).").max(500);

const creditSchema = z.object({
  credit_limit: amountSchema,
  credit_period_days: z.string().regex(/^\d{1,3}$/, "Whole days (0-365).").refine((value) => Number(value) <= 365, "At most 365 days."),
  reason,
});
type CreditValues = z.infer<typeof creditSchema>;

/** Change credit limit / period (customers.manage_credit); reason required and audited. */
export function CreditTermsDialog({ customer, onClose }: { customer: Customer; onClose: () => void }) {
  const queryClient = useQueryClient();
  const form = useForm<CreditValues>({
    resolver: zodResolver(creditSchema),
    defaultValues: {
      credit_limit: roundAmount(customer.credit_limit.amount, 2),
      credit_period_days: String(customer.credit_period_days),
      reason: "",
    },
  });
  const { errors, isSubmitting } = form.formState;

  const onSubmit = form.handleSubmit(async (values) => {
    try {
      const response = await api.put<ApiItem<Customer>>(`/customers/${customer.id}/credit-terms`, {
        credit_limit: values.credit_limit,
        credit_period_days: Number(values.credit_period_days),
        reason: values.reason,
      });
      toast.success(response.message ?? "Credit terms updated.");
      void queryClient.invalidateQueries({ queryKey: ["customers"] });
      onClose();
    } catch (error) {
      applyApiErrors(error, form.setError, ["credit_limit", "credit_period_days", "reason"]);
    }
  });

  return (
    <Dialog
      open
      onClose={onClose}
      title="Change credit terms"
      description={`Currency: ${customer.credit_limit.currency}. A limit of 0 means no credit.`}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" form="credit-form" loading={isSubmitting}>Save credit terms</Button>
        </>
      }
    >
      <form id="credit-form" onSubmit={onSubmit} noValidate className="grid gap-4 sm:grid-cols-2">
        <Field label="Credit limit" required error={errors.credit_limit?.message}>
          {(props) => <Input {...props} inputMode="decimal" {...form.register("credit_limit")} />}
        </Field>
        <Field label="Credit period (days)" required error={errors.credit_period_days?.message}>
          {(props) => <Input {...props} inputMode="numeric" {...form.register("credit_period_days")} />}
        </Field>
        <Field label="Reason" required className="sm:col-span-2" error={errors.reason?.message}>
          {(props) => <Input {...props} {...form.register("reason")} />}
        </Field>
      </form>
    </Dialog>
  );
}

const reassignSchema = z.object({ sales_representative_id: z.string(), reason });
type ReassignValues = z.infer<typeof reassignSchema>;

/** Assign another representative (customers.reassign); reason required and recorded. */
export function ReassignDialog({ customer, onClose }: { customer: Customer; onClose: () => void }) {
  const queryClient = useQueryClient();
  const reps = useActiveRepresentativeOptions();
  const form = useForm<ReassignValues>({
    resolver: zodResolver(reassignSchema),
    defaultValues: { sales_representative_id: customer.sales_representative?.id ?? "", reason: "" },
  });
  const { errors, isSubmitting } = form.formState;

  const onSubmit = form.handleSubmit(async (values) => {
    try {
      const response = await api.post<ApiItem<Customer>>(`/customers/${customer.id}/reassign`, {
        sales_representative_id: emptyToNull(values.sales_representative_id),
        reason: values.reason,
      });
      toast.success(response.message ?? "Representative reassigned.");
      void queryClient.invalidateQueries({ queryKey: ["customers"] });
      onClose();
    } catch (error) {
      applyApiErrors(error, form.setError, ["sales_representative_id", "reason"]);
    }
  });

  return (
    <Dialog
      open
      onClose={onClose}
      title="Reassign sales representative"
      description={`Currently: ${customer.sales_representative?.name ?? "not assigned"}.`}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" form="reassign-form" loading={isSubmitting}>Reassign</Button>
        </>
      }
    >
      <form id="reassign-form" onSubmit={onSubmit} noValidate className="grid gap-4">
        <Field label="New representative" error={errors.sales_representative_id?.message}>
          {(props) => (
            <Select {...props} {...form.register("sales_representative_id")}>
              <option value="">No representative</option>
              {reps.data?.map((rep) => <option key={rep.id} value={rep.id}>{rep.name} ({rep.code})</option>)}
            </Select>
          )}
        </Field>
        <Field label="Reason" required error={errors.reason?.message}>
          {(props) => <Input {...props} {...form.register("reason")} />}
        </Field>
      </form>
    </Dialog>
  );
}
