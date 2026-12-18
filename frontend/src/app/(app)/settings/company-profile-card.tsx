"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { useEffect } from "react";
import { useForm } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { Button } from "@/components/ui/button";
import { Field, Input } from "@/components/ui/form-controls";
import { Card, CardHeader } from "@/components/ui/surface";
import { ErrorState, Spinner } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import type { ApiItem, Organization } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { applyApiErrors, emptyToNull } from "@/lib/forms";
import { Permission } from "@/lib/permissions";

const schema = z.object({
  name: z.string().trim().min(1, "Enter the company name.").max(150),
  legal_name: z.string().max(200),
  registration_number: z.string().max(50),
  tax_identification_number: z.string().max(50),
  email: z.union([z.literal(""), z.email("Enter a valid email address.")]),
  phone: z.string().max(30).regex(/^[0-9+\-\s()]*$/, "Use digits, spaces and + - ( ) only."),
  address_line1: z.string().max(191),
  address_line2: z.string().max(191),
  city: z.string().max(100),
});
type Values = z.infer<typeof schema>;
const fields = Object.keys(schema.shape) as (keyof Values)[];

function toValues(organization: Organization): Values {
  return {
    name: organization.name,
    legal_name: organization.legal_name ?? "",
    registration_number: organization.registration_number ?? "",
    tax_identification_number: organization.tax_identification_number ?? "",
    email: organization.email ?? "",
    phone: organization.phone ?? "",
    address_line1: organization.address_line1 ?? "",
    address_line2: organization.address_line2 ?? "",
    city: organization.city ?? "",
  };
}

export function CompanyProfileCard() {
  const { can, refresh } = useAuth();
  const editable = can(Permission.OrganizationUpdate);
  const queryClient = useQueryClient();
  const organization = useQuery({
    queryKey: ["organization"],
    queryFn: () => api.get<ApiItem<Organization>>("/organization").then((response) => response.data),
  });
  const form = useForm<Values>({ resolver: zodResolver(schema) });
  const { errors, isSubmitting, isDirty } = form.formState;

  useEffect(() => {
    if (organization.data) form.reset(toValues(organization.data));
  }, [organization.data, form]);

  if (organization.isPending) return <Card><Spinner /></Card>;
  if (organization.isError) return <Card><ErrorState error={organization.error} onRetry={() => organization.refetch()} /></Card>;

  const onSubmit = form.handleSubmit(async (values) => {
    const payload = Object.fromEntries(
      Object.entries(values).map(([key, value]) => [key, key === "name" ? value : emptyToNull(value)]),
    );
    try {
      const response = await api.put<ApiItem<Organization>>("/organization", payload);
      toast.success(response.message ?? "Company profile updated.");
      queryClient.setQueryData(["organization"], response.data);
      await refresh();
    } catch (error) {
      applyApiErrors(error, form.setError, fields);
    }
  });

  const text = (name: keyof Values, label: string, required = false) => (
    <Field label={label} required={required} error={errors[name]?.message}>
      {(props) => <Input {...props} readOnly={!editable} {...form.register(name)} />}
    </Field>
  );

  return (
    <Card>
      <CardHeader
        title="Company profile"
        description={`Code ${organization.data.code} · Base currency ${organization.data.base_currency} · Time zone ${organization.data.timezone}`}
      />
      <form onSubmit={onSubmit} noValidate className="space-y-4 p-5">
        <div className="grid gap-4 sm:grid-cols-2">
          {text("name", "Trading name", true)}
          {text("legal_name", "Legal name")}
          {text("registration_number", "Business registration no.")}
          {text("tax_identification_number", "Tax identification no. (TIN)")}
          {text("email", "Email")}
          {text("phone", "Phone")}
          {text("address_line1", "Address line 1")}
          {text("address_line2", "Address line 2")}
          {text("city", "City")}
        </div>
        <p className="text-xs text-muted">Base currency and time zone are fixed at setup because financial records depend on them.</p>
        {editable && (
          <Button type="submit" loading={isSubmitting} disabled={!isDirty}>Save company profile</Button>
        )}
      </form>
    </Card>
  );
}
