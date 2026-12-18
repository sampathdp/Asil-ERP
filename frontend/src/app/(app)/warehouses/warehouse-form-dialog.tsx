"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useQueryClient } from "@tanstack/react-query";
import { useRouter } from "next/navigation";
import { useState } from "react";
import { useForm } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Field, Input, Select, Textarea } from "@/components/ui/form-controls";
import { api, newIdempotencyKey } from "@/lib/api/client";
import type { ApiItem, Warehouse } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { applyApiErrors, emptyToNull } from "@/lib/forms";
import { useBranchOptions } from "@/lib/hooks/use-options";
import { phoneSchema } from "@/lib/master-data";
import { Permission } from "@/lib/permissions";

const schema = z.object({
  code: z.string().trim().toUpperCase().regex(/^[A-Z0-9-]{2,20}$/, "2-20 letters, digits or dashes."),
  name: z.string().trim().min(1, "Enter a name.").max(150),
  branch_id: z.string().min(1, "Choose a branch."),
  phone: phoneSchema,
  address_line1: z.string().max(191),
  address_line2: z.string().max(191),
  city: z.string().max(100),
  district: z.string().max(50),
  notes: z.string().max(1000),
});
type Values = z.infer<typeof schema>;

const fields = ["code", "name", "branch_id", "phone", "address_line1", "address_line2", "city", "district", "notes"] as const;

export function WarehouseFormDialog({ warehouse, onClose }: { warehouse: Warehouse | null; onClose: () => void }) {
  const isCreate = warehouse === null;
  const { can } = useAuth();
  const router = useRouter();
  const queryClient = useQueryClient();
  const branches = useBranchOptions();
  const [idempotencyKey] = useState(newIdempotencyKey);

  const form = useForm<Values>({
    resolver: zodResolver(schema),
    defaultValues: {
      code: warehouse?.code ?? "",
      name: warehouse?.name ?? "",
      branch_id: warehouse?.branch?.id ?? "",
      phone: warehouse?.phone ?? "",
      address_line1: warehouse?.address_line1 ?? "",
      address_line2: warehouse?.address_line2 ?? "",
      city: warehouse?.city ?? "",
      district: warehouse?.district ?? "",
      notes: warehouse?.notes ?? "",
    },
  });
  const { errors, isSubmitting } = form.formState;

  // Keep the current branch selectable even if it is not in the active list.
  const branchOptions: { id: string; name: string }[] = (branches.data ?? []).map(({ id, name }) => ({ id, name }));
  const currentBranch = warehouse?.branch;
  if (currentBranch && !branchOptions.some((branch) => branch.id === currentBranch.id)) {
    branchOptions.unshift({ id: currentBranch.id, name: currentBranch.name });
  }

  const onSubmit = form.handleSubmit(async (values) => {
    const payload = {
      code: values.code,
      name: values.name,
      branch_id: values.branch_id,
      phone: emptyToNull(values.phone),
      address_line1: emptyToNull(values.address_line1),
      address_line2: emptyToNull(values.address_line2),
      city: emptyToNull(values.city),
      district: emptyToNull(values.district),
      notes: emptyToNull(values.notes),
    };
    try {
      const response = isCreate
        ? await api.post<ApiItem<Warehouse>>("/warehouses", payload, { idempotencyKey })
        : await api.put<ApiItem<Warehouse>>(`/warehouses/${warehouse.id}`, payload);
      toast.success(response.message ?? "Saved.");
      void queryClient.invalidateQueries({ queryKey: ["warehouses"] });
      onClose();
      if (isCreate) router.push(`/warehouses/${response.data.id}`);
    } catch (error) {
      applyApiErrors(error, form.setError, fields);
    }
  });

  return (
    <Dialog
      open
      onClose={onClose}
      size="lg"
      title={isCreate ? "New warehouse" : `Edit ${warehouse.name}`}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" form="warehouse-form" loading={isSubmitting}>{isCreate ? "Create warehouse" : "Save changes"}</Button>
        </>
      }
    >
      <form id="warehouse-form" onSubmit={onSubmit} noValidate className="grid gap-4 sm:grid-cols-2">
        <Field label="Code" required error={errors.code?.message}>
          {(props) => <Input {...props} className="font-mono uppercase" {...form.register("code")} />}
        </Field>
        <Field label="Name" required error={errors.name?.message}>
          {(props) => <Input {...props} {...form.register("name")} />}
        </Field>
        <Field
          label="Branch"
          required
          hint={can(Permission.BranchesView) ? undefined : "Listing branches needs the branches.view permission."}
          error={errors.branch_id?.message}
        >
          {(props) => (
            <Select {...props} {...form.register("branch_id")}>
              <option value="">Choose…</option>
              {branchOptions.map((branch) => <option key={branch.id} value={branch.id}>{branch.name}</option>)}
            </Select>
          )}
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
        <Field label="Notes" className="sm:col-span-2" error={errors.notes?.message}>
          {(props) => <Textarea {...props} rows={3} {...form.register("notes")} />}
        </Field>
      </form>
    </Dialog>
  );
}
