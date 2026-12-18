"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useQueryClient } from "@tanstack/react-query";
import { useForm } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Checkbox, Field, Input, Select } from "@/components/ui/form-controls";
import { api } from "@/lib/api/client";
import type { ApiItem, Branch, BranchType } from "@/lib/api/types";
import { applyApiErrors, emptyToNull } from "@/lib/forms";

export const branchTypes: { value: BranchType; label: string }[] = [
  { value: "head_office", label: "Head office" },
  { value: "warehouse", label: "Warehouse" },
  { value: "showroom", label: "Showroom" },
  { value: "outlet", label: "Outlet" },
];

const phone = z.string().max(30).regex(/^[0-9+\-\s()]*$/, "Use digits, spaces and + - ( ) only.");

const schema = z.object({
  code: z.string().trim().toUpperCase().regex(/^[A-Z0-9-]{2,20}$/, "2-20 capital letters, digits or -."),
  name: z.string().trim().min(1, "Enter the branch name.").max(150),
  type: z.enum(["head_office", "warehouse", "showroom", "outlet"]),
  is_active: z.boolean(),
  email: z.union([z.literal(""), z.email("Enter a valid email address.")]),
  phone,
  address_line1: z.string().max(191),
  address_line2: z.string().max(191),
  city: z.string().max(100),
  district: z.string().max(50),
});
type Values = z.infer<typeof schema>;

const fields = ["code", "name", "type", "is_active", "email", "phone", "address_line1", "address_line2", "city", "district"] as const;

export function BranchFormDialog({ branch, onClose }: { branch: Branch | null; onClose: () => void }) {
  const isCreate = branch === null;
  const queryClient = useQueryClient();
  const form = useForm<Values>({
    resolver: zodResolver(schema),
    defaultValues: {
      code: branch?.code ?? "",
      name: branch?.name ?? "",
      type: branch?.type ?? "outlet",
      is_active: branch?.is_active ?? true,
      email: branch?.email ?? "",
      phone: branch?.phone ?? "",
      address_line1: branch?.address_line1 ?? "",
      address_line2: branch?.address_line2 ?? "",
      city: branch?.city ?? "",
      district: branch?.district ?? "",
    },
  });
  const { errors, isSubmitting } = form.formState;

  const onSubmit = form.handleSubmit(async (values) => {
    const payload = {
      ...values,
      email: emptyToNull(values.email),
      phone: emptyToNull(values.phone),
      address_line1: emptyToNull(values.address_line1),
      address_line2: emptyToNull(values.address_line2),
      city: emptyToNull(values.city),
      district: emptyToNull(values.district),
    };
    try {
      const response = isCreate
        ? await api.post<ApiItem<Branch>>("/branches", payload)
        : await api.put<ApiItem<Branch>>(`/branches/${branch.id}`, payload);
      toast.success(response.message ?? "Branch saved.");
      void queryClient.invalidateQueries({ queryKey: ["branches"] });
      void queryClient.invalidateQueries({ queryKey: ["dashboard"] });
      onClose();
    } catch (error) {
      applyApiErrors(error, form.setError, fields);
    }
  });

  return (
    <Dialog
      open
      onClose={onClose}
      size="lg"
      title={isCreate ? "New branch" : `Edit ${branch.name}`}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" form="branch-form" loading={isSubmitting}>{isCreate ? "Create branch" : "Save changes"}</Button>
        </>
      }
    >
      <form id="branch-form" onSubmit={onSubmit} noValidate className="grid gap-4 sm:grid-cols-2">
        <Field label="Code" required hint="Short unique code, e.g. WH-KDY." error={errors.code?.message}>
          {(props) => <Input {...props} className="uppercase" {...form.register("code")} />}
        </Field>
        <Field label="Name" required error={errors.name?.message}>
          {(props) => <Input {...props} {...form.register("name")} />}
        </Field>
        <Field label="Type" required error={errors.type?.message}>
          {(props) => (
            <Select {...props} {...form.register("type")}>
              {branchTypes.map((type) => <option key={type.value} value={type.value}>{type.label}</option>)}
            </Select>
          )}
        </Field>
        <div className="flex items-end pb-2">
          <label className="flex items-center gap-2 text-sm text-ink-soft">
            <Checkbox {...form.register("is_active")} /> Active
          </label>
        </div>
        <Field label="Email" error={errors.email?.message}>
          {(props) => <Input {...props} type="email" {...form.register("email")} />}
        </Field>
        <Field label="Phone" error={errors.phone?.message}>
          {(props) => <Input {...props} type="tel" {...form.register("phone")} />}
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
        <Field label="District" error={errors.district?.message}>
          {(props) => <Input {...props} {...form.register("district")} />}
        </Field>
      </form>
    </Dialog>
  );
}
