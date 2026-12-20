"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useQueryClient } from "@tanstack/react-query";
import { useRouter } from "next/navigation";
import { useState } from "react";
import { useForm } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { paymentMethodOptions, paymentTermsOptions, supplierTypeOptions } from "@/components/suppliers/supplier-status";
import { Button } from "@/components/ui/button";
import { Field, Input, Select, Textarea } from "@/components/ui/form-controls";
import { Card, CardHeader } from "@/components/ui/surface";
import { api, newIdempotencyKey } from "@/lib/api/client";
import type { ApiItem, Supplier } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { applyApiErrors, emptyToNull } from "@/lib/forms";
import { amountSchema, phoneSchema } from "@/lib/master-data";
import { Permission } from "@/lib/permissions";

const optionalAmount = z.union([z.literal(""), amountSchema]);

export const supplierSchema = z
  .object({
    name: z.string().trim().min(1, "Enter the supplier name.").max(191),
    supplier_type: z.enum(["local", "foreign", "manufacturer", "distributor", "import_agent", "other"]),
    country_code: z.string().trim().toUpperCase().regex(/^[A-Z]{2}$/, "Two-letter country code, e.g. LK."),
    business_registration_number: z.string().trim().max(60),
    tax_registration_number: z.string().trim().max(60),
    contact_person: z.string().trim().max(150),
    email: z.union([z.literal(""), z.email("Enter a valid email address.")]),
    phone: phoneSchema,
    secondary_phone: phoneSchema,
    website: z.union([z.literal(""), z.url({ protocol: /^https?$/, message: "Start with http:// or https://" })]),
    address_line1: z.string().trim().max(191),
    address_line2: z.string().trim().max(191),
    city: z.string().trim().max(100),
    state_region: z.string().trim().max(100),
    postal_code: z.string().trim().max(20),
    notes: z.string().max(5000),
    internal_description: z.string().max(5000),
    // Optional proposed terms, only sent when the block is switched on.
    add_terms: z.boolean(),
    payment_terms_type: z.enum(["cash_before_delivery", "cash_on_delivery", "credit", "advance_payment", "custom"]),
    currency_code: z.string().trim().toUpperCase(),
    credit_period_days: z.string().regex(/^\d{0,3}$/, "Whole days (0-365)."),
    credit_limit: optionalAmount,
    payment_due_days: z.string().regex(/^\d{0,3}$/, "Whole days (0-365)."),
    default_payment_method: z.string(),
    // Optional bank account.
    add_bank: z.boolean(),
    bank_account_name: z.string().trim().max(150),
    bank_name: z.string().trim().max(150),
    bank_account_number: z.string().trim(),
  })
  .superRefine((values, ctx) => {
    if (values.add_terms) {
      if (!/^[A-Z]{3}$/.test(values.currency_code)) {
        ctx.addIssue({ code: "custom", path: ["currency_code"], message: "Three-letter currency code, e.g. LKR." });
      }
      if (values.payment_terms_type === "credit" && values.credit_period_days === "") {
        ctx.addIssue({ code: "custom", path: ["credit_period_days"], message: "Enter the credit period for credit terms." });
      }
    }
    if (values.add_bank) {
      if (values.bank_account_name === "") ctx.addIssue({ code: "custom", path: ["bank_account_name"], message: "Enter the account name." });
      if (values.bank_name === "") ctx.addIssue({ code: "custom", path: ["bank_name"], message: "Enter the bank name." });
      if (!/^[A-Za-z0-9\-\s]{4,50}$/.test(values.bank_account_number)) {
        ctx.addIssue({ code: "custom", path: ["bank_account_number"], message: "4-50 letters, digits, spaces or dashes." });
      }
    }
  });
export type SupplierFormValues = z.infer<typeof supplierSchema>;

const profileFields = [
  "name", "supplier_type", "country_code", "business_registration_number", "tax_registration_number", "contact_person",
  "email", "phone", "secondary_phone", "website", "address_line1", "address_line2", "city", "state_region", "postal_code",
  "notes", "internal_description",
] as const;

const serverFieldMap: Record<string, keyof SupplierFormValues> = {
  "terms.payment_terms_type": "payment_terms_type",
  "terms.currency_code": "currency_code",
  "terms.credit_period_days": "credit_period_days",
  "terms.credit_limit": "credit_limit",
  "terms.payment_due_days": "payment_due_days",
  "bank_account.account_name": "bank_account_name",
  "bank_account.bank_name": "bank_name",
  "bank_account.account_number": "bank_account_number",
};

export function SupplierForm({ supplier }: { supplier: Supplier | null }) {
  const isCreate = supplier === null;
  const { can } = useAuth();
  const router = useRouter();
  const queryClient = useQueryClient();
  const [idempotencyKey] = useState(newIdempotencyKey);

  const form = useForm<SupplierFormValues>({
    resolver: zodResolver(supplierSchema),
    defaultValues: {
      name: supplier?.name ?? "",
      supplier_type: supplier?.supplier_type ?? "local",
      country_code: supplier?.country_code ?? "LK",
      business_registration_number: supplier?.business_registration_number ?? "",
      tax_registration_number: supplier?.tax_registration_number ?? "",
      contact_person: supplier?.contact_person ?? "",
      email: supplier?.email ?? "",
      phone: supplier?.phone ?? "",
      secondary_phone: supplier?.secondary_phone ?? "",
      website: supplier?.website ?? "",
      address_line1: supplier?.address_line1 ?? "",
      address_line2: supplier?.address_line2 ?? "",
      city: supplier?.city ?? "",
      state_region: supplier?.state_region ?? "",
      postal_code: supplier?.postal_code ?? "",
      notes: supplier?.notes ?? "",
      internal_description: supplier?.internal_description ?? "",
      add_terms: false,
      payment_terms_type: "credit",
      currency_code: "LKR",
      credit_period_days: "",
      credit_limit: "",
      payment_due_days: "",
      default_payment_method: "",
      add_bank: false,
      bank_account_name: "",
      bank_name: "",
      bank_account_number: "",
    },
  });
  const { errors, isSubmitting } = form.formState;
  const addTerms = form.watch("add_terms");
  const addBank = form.watch("add_bank");
  const paymentTerms = form.watch("payment_terms_type");
  const canBank = isCreate && can(Permission.SuppliersManageBankDetails);

  const onSubmit = form.handleSubmit(async (values) => {
    const profile = {
      name: values.name,
      supplier_type: values.supplier_type,
      country_code: values.country_code,
      business_registration_number: emptyToNull(values.business_registration_number),
      tax_registration_number: emptyToNull(values.tax_registration_number),
      contact_person: emptyToNull(values.contact_person),
      email: emptyToNull(values.email),
      phone: emptyToNull(values.phone),
      secondary_phone: emptyToNull(values.secondary_phone),
      website: emptyToNull(values.website),
      address_line1: emptyToNull(values.address_line1),
      address_line2: emptyToNull(values.address_line2),
      city: emptyToNull(values.city),
      state_region: emptyToNull(values.state_region),
      postal_code: emptyToNull(values.postal_code),
      notes: emptyToNull(values.notes),
      internal_description: emptyToNull(values.internal_description),
    };
    try {
      const response = isCreate
        ? await api.post<ApiItem<Supplier>>(
            "/suppliers",
            {
              ...profile,
              terms: values.add_terms
                ? {
                    payment_terms_type: values.payment_terms_type,
                    currency_code: values.currency_code,
                    credit_period_days: values.credit_period_days === "" ? null : Number(values.credit_period_days),
                    credit_limit: emptyToNull(values.credit_limit),
                    payment_due_days: values.payment_due_days === "" ? null : Number(values.payment_due_days),
                    default_payment_method: emptyToNull(values.default_payment_method),
                  }
                : null,
              bank_account:
                canBank && values.add_bank
                  ? { account_name: values.bank_account_name, bank_name: values.bank_name, account_number: values.bank_account_number }
                  : null,
            },
            { idempotencyKey },
          )
        : await api.put<ApiItem<Supplier>>(`/suppliers/${supplier.id}`, profile);
      toast.success(response.message ?? "Saved.");
      void queryClient.invalidateQueries({ queryKey: ["suppliers"] });
      router.push(`/suppliers/${response.data.id}`);
    } catch (error) {
      applyApiErrors(error, form.setError, profileFields);
      mapNestedErrors(error, form.setError);
    }
  });

  return (
    <form onSubmit={onSubmit} noValidate className="space-y-6" aria-label={isCreate ? "Register supplier" : "Edit supplier"}>
      <Card>
        <CardHeader title="Supplier details" description={isCreate ? "The supplier code is assigned automatically. Nothing else is required to save a draft." : undefined} />
        <div className="grid gap-4 p-5 sm:grid-cols-2 lg:grid-cols-3">
          <Field label="Supplier name" required error={errors.name?.message}>
            {(props) => <Input {...props} {...form.register("name")} />}
          </Field>
          <Field label="Supplier type" required error={errors.supplier_type?.message}>
            {(props) => (
              <Select {...props} {...form.register("supplier_type")}>
                {supplierTypeOptions.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
              </Select>
            )}
          </Field>
          <Field label="Country code" required hint="ISO 3166 alpha-2, e.g. LK, CN, IN." error={errors.country_code?.message}>
            {(props) => <Input {...props} maxLength={2} className="uppercase" {...form.register("country_code")} />}
          </Field>
          <Field label="Business registration no." error={errors.business_registration_number?.message}>
            {(props) => <Input {...props} className="uppercase" {...form.register("business_registration_number")} />}
          </Field>
          <Field label="Tax registration no." error={errors.tax_registration_number?.message}>
            {(props) => <Input {...props} className="uppercase" {...form.register("tax_registration_number")} />}
          </Field>
          <Field label="Contact person" error={errors.contact_person?.message}>
            {(props) => <Input {...props} {...form.register("contact_person")} />}
          </Field>
          <Field label="Email" error={errors.email?.message}>
            {(props) => <Input {...props} type="email" {...form.register("email")} />}
          </Field>
          <Field label="Phone" error={errors.phone?.message}>
            {(props) => <Input {...props} type="tel" {...form.register("phone")} />}
          </Field>
          <Field label="Secondary phone" error={errors.secondary_phone?.message}>
            {(props) => <Input {...props} type="tel" {...form.register("secondary_phone")} />}
          </Field>
          <Field label="Website" error={errors.website?.message}>
            {(props) => <Input {...props} placeholder="https://" {...form.register("website")} />}
          </Field>
          <Field label="Address line 1" error={errors.address_line1?.message}>
            {(props) => <Input {...props} {...form.register("address_line1")} />}
          </Field>
          <Field label="Address line 2" error={errors.address_line2?.message}>
            {(props) => <Input {...props} {...form.register("address_line2")} />}
          </Field>
          <Field label="City" error={errors.city?.message}>
            {(props) => <Input {...props} {...form.register("city")} />}
          </Field>
          <Field label="State / region" error={errors.state_region?.message}>
            {(props) => <Input {...props} {...form.register("state_region")} />}
          </Field>
          <Field label="Postal code" error={errors.postal_code?.message}>
            {(props) => <Input {...props} {...form.register("postal_code")} />}
          </Field>
          <div className="sm:col-span-2 lg:col-span-3 grid gap-4 sm:grid-cols-2">
            <Field label="Notes" error={errors.notes?.message}>
              {(props) => <Textarea {...props} rows={3} {...form.register("notes")} />}
            </Field>
            <Field label="Internal description" error={errors.internal_description?.message}>
              {(props) => <Textarea {...props} rows={3} {...form.register("internal_description")} />}
            </Field>
          </div>
        </div>
      </Card>

      {isCreate && (
        <Card>
          <CardHeader title="Proposed commercial terms" description="Optional now. Terms are required before the supplier can be submitted, and can be added later." />
          <div className="p-5">
            <label className="flex items-center gap-2 text-sm font-medium text-ink-soft">
              <input type="checkbox" className="size-4" {...form.register("add_terms")} /> Add commercial terms now
            </label>
            {addTerms && (
              <div className="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <Field label="Payment terms" required error={errors.payment_terms_type?.message}>
                  {(props) => (
                    <Select {...props} {...form.register("payment_terms_type")}>
                      {paymentTermsOptions.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
                    </Select>
                  )}
                </Field>
                <Field label="Currency" required hint="ISO 4217, e.g. LKR, USD." error={errors.currency_code?.message}>
                  {(props) => <Input {...props} maxLength={3} className="uppercase" {...form.register("currency_code")} />}
                </Field>
                <Field label="Default payment method" error={errors.default_payment_method?.message}>
                  {(props) => (
                    <Select {...props} {...form.register("default_payment_method")}>
                      <option value="">Not set</option>
                      {paymentMethodOptions.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
                    </Select>
                  )}
                </Field>
                {paymentTerms === "credit" && (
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
              </div>
            )}
          </div>
        </Card>
      )}

      {canBank && (
        <Card>
          <CardHeader title="Bank account" description="Optional. Stored encrypted; more accounts can be added later." />
          <div className="p-5">
            <label className="flex items-center gap-2 text-sm font-medium text-ink-soft">
              <input type="checkbox" className="size-4" {...form.register("add_bank")} /> Add a bank account now
            </label>
            {addBank && (
              <div className="mt-4 grid gap-4 sm:grid-cols-3">
                <Field label="Account name" required error={errors.bank_account_name?.message}>
                  {(props) => <Input {...props} {...form.register("bank_account_name")} />}
                </Field>
                <Field label="Bank name" required error={errors.bank_name?.message}>
                  {(props) => <Input {...props} {...form.register("bank_name")} />}
                </Field>
                <Field label="Account number" required error={errors.bank_account_number?.message}>
                  {(props) => <Input {...props} autoComplete="off" {...form.register("bank_account_number")} />}
                </Field>
              </div>
            )}
          </div>
        </Card>
      )}

      <div className="flex justify-end gap-2">
        <Button variant="secondary" onClick={() => router.back()}>Cancel</Button>
        <Button type="submit" loading={isSubmitting}>{isCreate ? "Save draft" : "Save changes"}</Button>
      </div>
    </form>
  );
}

function mapNestedErrors(error: unknown, setError: (name: keyof SupplierFormValues, error: { type: string; message: string }) => void) {
  const errors = (error as { errors?: Record<string, string[]> } | null)?.errors;
  if (!errors) return;
  for (const [key, field] of Object.entries(serverFieldMap)) {
    const message = errors[key]?.[0];
    if (message) setError(field, { type: "server", message });
  }
}
