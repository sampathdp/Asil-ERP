"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useQueryClient } from "@tanstack/react-query";
import { useRouter } from "next/navigation";
import { useState } from "react";
import { Controller, useForm } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { DocumentField } from "@/components/master-data/document-field";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Field, Input, Select } from "@/components/ui/form-controls";
import { api, isApiError, newIdempotencyKey } from "@/lib/api/client";
import type { ApiItem, Customer, FileRecord } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { applyApiErrors, emptyToNull } from "@/lib/forms";
import { useActiveRepresentativeOptions } from "@/lib/hooks/use-options";
import { NIC_PATTERN, amountSchema, phoneSchema } from "@/lib/master-data";
import { Permission } from "@/lib/permissions";

const coordinate = z.string().trim().regex(/^(-?\d{1,3}(\.\d{1,7})?)?$/, "Decimal degrees, up to 7 decimals.");

const schema = z
  .object({
    shop_name: z.string().trim().min(1, "Enter the shop name.").max(150),
    owner_name: z.string().trim().min(1, "Enter the owner's name.").max(150),
    br_number: z.string().trim().max(50),
    owner_nic_number: z.union([z.literal(""), z.string().trim().toUpperCase().regex(NIC_PATTERN, "9 digits + V/X, or 12 digits.")]),
    address_line1: z.string().trim().min(1, "Enter the address.").max(191),
    address_line2: z.string().max(191),
    city: z.string().max(100),
    district: z.string().max(50),
    latitude: coordinate,
    longitude: coordinate,
    phone: phoneSchema.refine((value) => value.trim() !== "", "Enter a phone number."),
    email: z.union([z.literal(""), z.email("Enter a valid email address.")]),
    whatsapp_number: phoneSchema,
    sales_representative_id: z.string(),
    credit_limit: z.union([z.literal(""), amountSchema]),
    credit_period_days: z.string().regex(/^\d{0,3}$/, "Whole days (0-365)."),
    br_document: z.custom<FileRecord | null>(),
    owner_nic_document: z.custom<FileRecord | null>(),
  })
  .refine((values) => (values.latitude === "") === (values.longitude === ""), {
    message: "Enter both latitude and longitude, or neither.",
    path: ["longitude"],
  });
type Values = z.infer<typeof schema>;

const fields = [
  "shop_name", "owner_name", "br_number", "owner_nic_number", "address_line1", "address_line2", "city", "district",
  "latitude", "longitude", "phone", "email", "whatsapp_number", "sales_representative_id", "credit_limit", "credit_period_days",
] as const;

export function CustomerFormDialog({ customer, onClose }: { customer: Customer | null; onClose: () => void }) {
  const isCreate = customer === null;
  const { can } = useAuth();
  const router = useRouter();
  const queryClient = useQueryClient();
  const reps = useActiveRepresentativeOptions();
  const [idempotencyKey] = useState(newIdempotencyKey);
  const [documentErrors, setDocumentErrors] = useState<{ br?: string; nic?: string }>({});

  const form = useForm<Values>({
    resolver: zodResolver(schema),
    defaultValues: {
      shop_name: customer?.shop_name ?? "",
      owner_name: customer?.owner_name ?? "",
      br_number: customer?.br_number ?? "",
      owner_nic_number: customer?.owner_nic_number ?? "",
      address_line1: customer?.address_line1 ?? "",
      address_line2: customer?.address_line2 ?? "",
      city: customer?.city ?? "",
      district: customer?.district ?? "",
      latitude: customer?.latitude ?? "",
      longitude: customer?.longitude ?? "",
      phone: customer?.phone ?? "",
      email: customer?.email ?? "",
      whatsapp_number: customer?.whatsapp_number ?? "",
      sales_representative_id: "",
      credit_limit: "",
      credit_period_days: "",
      br_document: customer?.br_document ?? null,
      owner_nic_document: customer?.owner_nic_document ?? null,
    },
  });
  const { errors, isSubmitting } = form.formState;

  const onSubmit = form.handleSubmit(async (values) => {
    const profile = {
      shop_name: values.shop_name,
      owner_name: values.owner_name,
      br_number: emptyToNull(values.br_number),
      owner_nic_number: emptyToNull(values.owner_nic_number),
      address_line1: values.address_line1,
      address_line2: emptyToNull(values.address_line2),
      city: emptyToNull(values.city),
      district: emptyToNull(values.district),
      latitude: emptyToNull(values.latitude),
      longitude: emptyToNull(values.longitude),
      phone: values.phone,
      email: emptyToNull(values.email),
      whatsapp_number: emptyToNull(values.whatsapp_number),
      br_document_id: values.br_document?.id ?? null,
      owner_nic_document_id: values.owner_nic_document?.id ?? null,
    };
    try {
      const response = isCreate
        ? await api.post<ApiItem<Customer>>(
            "/customers",
            {
              ...profile,
              sales_representative_id: emptyToNull(values.sales_representative_id),
              credit_limit: emptyToNull(values.credit_limit),
              credit_period_days: values.credit_period_days === "" ? null : Number(values.credit_period_days),
            },
            { idempotencyKey },
          )
        : await api.put<ApiItem<Customer>>(`/customers/${customer.id}`, profile);
      toast.success(response.message ?? "Saved.");
      void queryClient.invalidateQueries({ queryKey: ["customers"] });
      onClose();
      if (isCreate) router.push(`/customers/${response.data.id}`);
    } catch (error) {
      applyApiErrors(error, form.setError, fields);
      setDocumentErrors(
        isApiError(error) ? { br: error.fieldError("br_document_id"), nic: error.fieldError("owner_nic_document_id") } : {},
      );
    }
  });

  return (
    <Dialog
      open
      onClose={onClose}
      size="xl"
      title={isCreate ? "Register customer" : `Edit ${customer.shop_name}`}
      description={
        isCreate
          ? "The shop code is assigned automatically. The registration and its credit terms need approval."
          : "The representative and credit terms are changed from the customer page, with a reason."
      }
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" form="customer-form" loading={isSubmitting}>{isCreate ? "Register" : "Save changes"}</Button>
        </>
      }
    >
      <form id="customer-form" onSubmit={onSubmit} noValidate className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        <Field label="Shop name" required error={errors.shop_name?.message}>
          {(props) => <Input {...props} {...form.register("shop_name")} />}
        </Field>
        <Field label="Owner name" required error={errors.owner_name?.message}>
          {(props) => <Input {...props} {...form.register("owner_name")} />}
        </Field>
        <Field label="Phone" required error={errors.phone?.message}>
          {(props) => <Input {...props} type="tel" {...form.register("phone")} />}
        </Field>
        <Field label="WhatsApp" error={errors.whatsapp_number?.message}>
          {(props) => <Input {...props} type="tel" {...form.register("whatsapp_number")} />}
        </Field>
        <Field label="Email" error={errors.email?.message}>
          {(props) => <Input {...props} type="email" {...form.register("email")} />}
        </Field>
        <Field label="BR number" error={errors.br_number?.message}>
          {(props) => <Input {...props} className="uppercase" {...form.register("br_number")} />}
        </Field>
        <Field label="Owner NIC" error={errors.owner_nic_number?.message}>
          {(props) => <Input {...props} className="uppercase" {...form.register("owner_nic_number")} />}
        </Field>
        <Field label="Address line 1" required error={errors.address_line1?.message}>
          {(props) => <Input {...props} {...form.register("address_line1")} />}
        </Field>
        <Field label="Address line 2" error={errors.address_line2?.message}>
          {(props) => <Input {...props} {...form.register("address_line2")} />}
        </Field>
        <Field label="City" error={errors.city?.message}>
          {(props) => <Input {...props} {...form.register("city")} />}
        </Field>
        <Field label="District" error={errors.district?.message}>
          {(props) => <Input {...props} {...form.register("district")} />}
        </Field>
        <div className="grid grid-cols-2 gap-2">
          <Field label="Latitude" error={errors.latitude?.message}>
            {(props) => <Input {...props} inputMode="decimal" placeholder="6.9271" {...form.register("latitude")} />}
          </Field>
          <Field label="Longitude" error={errors.longitude?.message}>
            {(props) => <Input {...props} inputMode="decimal" placeholder="79.8612" {...form.register("longitude")} />}
          </Field>
        </div>
        {isCreate && (
          <>
            {can(Permission.SalesRepsView) && (
              <Field label="Sales representative" error={errors.sales_representative_id?.message}>
                {(props) => (
                  <Select {...props} {...form.register("sales_representative_id")}>
                    <option value="">Not assigned</option>
                    {reps.data?.map((rep) => <option key={rep.id} value={rep.id}>{rep.name} ({rep.code})</option>)}
                  </Select>
                )}
              </Field>
            )}
            <Field label="Proposed credit limit (LKR)" hint="0 or empty = no credit." error={errors.credit_limit?.message}>
              {(props) => <Input {...props} inputMode="decimal" placeholder="0.00" {...form.register("credit_limit")} />}
            </Field>
            <Field label="Credit period (days)" hint="Empty = company default." error={errors.credit_period_days?.message}>
              {(props) => <Input {...props} inputMode="numeric" {...form.register("credit_period_days")} />}
            </Field>
          </>
        )}
        <div className="sm:col-span-2 lg:col-span-3 grid gap-4 sm:grid-cols-2">
          <Controller
            control={form.control}
            name="br_document"
            render={({ field }) => (
              <DocumentField label="BR copy" category="business_registration" value={field.value} onChange={field.onChange} error={documentErrors.br} />
            )}
          />
          <Controller
            control={form.control}
            name="owner_nic_document"
            render={({ field }) => (
              <DocumentField label="Owner NIC copy" category="identity_document" value={field.value} onChange={field.onChange} error={documentErrors.nic} />
            )}
          />
        </div>
      </form>
    </Dialog>
  );
}
