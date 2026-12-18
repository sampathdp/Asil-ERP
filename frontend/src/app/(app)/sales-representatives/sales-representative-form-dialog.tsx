"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useQuery, useQueryClient } from "@tanstack/react-query";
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
import type { ApiItem, ApiList, FileRecord, SalesRepresentative, User } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { applyApiErrors, emptyToNull } from "@/lib/forms";
import { NIC_PATTERN, phoneSchema } from "@/lib/master-data";
import { Permission } from "@/lib/permissions";

const schema = z.object({
  name: z.string().trim().min(1, "Enter the name.").max(150),
  nic_number: z.string().trim().toUpperCase().regex(NIC_PATTERN, "9 digits + V/X, or 12 digits."),
  phone: phoneSchema.refine((value) => value.trim() !== "", "Enter a phone number."),
  email: z.union([z.literal(""), z.email("Enter a valid email address.")]),
  address_line1: z.string().trim().min(1, "Enter the address.").max(191),
  address_line2: z.string().max(191),
  city: z.string().max(100),
  district: z.string().max(50),
  user_id: z.string(),
  nic_document: z.custom<FileRecord | null>(),
});
type Values = z.infer<typeof schema>;

const fields = ["name", "nic_number", "phone", "email", "address_line1", "address_line2", "city", "district", "user_id"] as const;

export function SalesRepresentativeFormDialog({ representative, onClose }: { representative: SalesRepresentative | null; onClose: () => void }) {
  const isCreate = representative === null;
  const { can } = useAuth();
  const router = useRouter();
  const queryClient = useQueryClient();
  const [idempotencyKey] = useState(newIdempotencyKey);
  const [documentError, setDocumentError] = useState<string>();

  // Linking a login account is optional and needs permission to list users.
  const users = useQuery({
    queryKey: ["users", "options"],
    queryFn: () => api.get<ApiList<User>>("/users", { query: { per_page: 100, sort: "name", filter: { status: "active" } } }).then((r) => r.data),
    enabled: can(Permission.UsersView),
    staleTime: 5 * 60_000,
  });

  const form = useForm<Values>({
    resolver: zodResolver(schema),
    defaultValues: {
      name: representative?.name ?? "",
      nic_number: representative?.nic_number ?? "",
      phone: representative?.phone ?? "",
      email: representative?.email ?? "",
      address_line1: representative?.address_line1 ?? "",
      address_line2: representative?.address_line2 ?? "",
      city: representative?.city ?? "",
      district: representative?.district ?? "",
      user_id: representative?.user?.id ?? "",
      nic_document: representative?.nic_document ?? null,
    },
  });
  const { errors, isSubmitting } = form.formState;

  const onSubmit = form.handleSubmit(async (values) => {
    const payload = {
      name: values.name,
      nic_number: values.nic_number,
      phone: values.phone,
      email: emptyToNull(values.email),
      address_line1: values.address_line1,
      address_line2: emptyToNull(values.address_line2),
      city: emptyToNull(values.city),
      district: emptyToNull(values.district),
      user_id: emptyToNull(values.user_id),
      nic_document_id: values.nic_document?.id ?? null,
    };
    try {
      const response = isCreate
        ? await api.post<ApiItem<SalesRepresentative>>("/sales-representatives", payload, { idempotencyKey })
        : await api.put<ApiItem<SalesRepresentative>>(`/sales-representatives/${representative.id}`, payload);
      toast.success(response.message ?? "Saved.");
      void queryClient.invalidateQueries({ queryKey: ["sales-representatives"] });
      onClose();
      if (isCreate) router.push(`/sales-representatives/${response.data.id}`);
    } catch (error) {
      applyApiErrors(error, form.setError, fields);
      setDocumentError(isApiError(error) ? error.fieldError("nic_document_id") : undefined);
    }
  });

  return (
    <Dialog
      open
      onClose={onClose}
      size="lg"
      title={isCreate ? "Register sales representative" : `Edit ${representative.name}`}
      description={isCreate ? "The code is assigned automatically. New registrations need approval." : undefined}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" form="rep-form" loading={isSubmitting}>{isCreate ? "Register" : "Save changes"}</Button>
        </>
      }
    >
      <form id="rep-form" onSubmit={onSubmit} noValidate className="grid gap-4 sm:grid-cols-2">
        <Field label="Full name" required error={errors.name?.message}>
          {(props) => <Input {...props} autoComplete="off" {...form.register("name")} />}
        </Field>
        <Field label="NIC number" required error={errors.nic_number?.message}>
          {(props) => <Input {...props} className="uppercase" {...form.register("nic_number")} />}
        </Field>
        <Field label="Phone" required error={errors.phone?.message}>
          {(props) => <Input {...props} type="tel" {...form.register("phone")} />}
        </Field>
        <Field label="Email" error={errors.email?.message}>
          {(props) => <Input {...props} type="email" {...form.register("email")} />}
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
        {can(Permission.UsersView) && (
          <Field label="Login account" hint="Optional. Links the representative to a user." error={errors.user_id?.message}>
            {(props) => (
              <Select {...props} {...form.register("user_id")}>
                <option value="">Not linked</option>
                {users.data?.map((user) => <option key={user.id} value={user.id}>{user.name} ({user.email})</option>)}
              </Select>
            )}
          </Field>
        )}
        <div className="sm:col-span-2">
          <Controller
            control={form.control}
            name="nic_document"
            render={({ field }) => (
              <DocumentField label="NIC copy" category="identity_document" value={field.value} onChange={field.onChange} error={documentError} />
            )}
          />
        </div>
      </form>
    </Dialog>
  );
}
