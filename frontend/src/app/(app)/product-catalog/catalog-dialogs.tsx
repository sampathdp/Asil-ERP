"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useQueryClient } from "@tanstack/react-query";
import { useState } from "react";
import { useForm } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Checkbox, Field, Input, Select } from "@/components/ui/form-controls";
import { api, newIdempotencyKey } from "@/lib/api/client";
import type { ApiItem, ProductCategory, UnitOfMeasure } from "@/lib/api/types";
import { applyApiErrors, emptyToNull } from "@/lib/forms";
import { useCategoryOptions } from "@/lib/hooks/use-options";

const categorySchema = z.object({
  code: z.string().trim().toUpperCase().regex(/^[A-Z0-9-]{2,20}$/, "2-20 letters, digits or dashes."),
  name: z.string().trim().min(1, "Enter a name.").max(100),
  description: z.string().max(500),
  parent_id: z.string(),
  is_active: z.boolean(),
});
type CategoryValues = z.infer<typeof categorySchema>;

export function CategoryFormDialog({ category, onClose }: { category: ProductCategory | null; onClose: () => void }) {
  const isCreate = category === null;
  const queryClient = useQueryClient();
  const categories = useCategoryOptions();
  const [idempotencyKey] = useState(newIdempotencyKey);
  const form = useForm<CategoryValues>({
    resolver: zodResolver(categorySchema),
    defaultValues: {
      code: category?.code ?? "",
      name: category?.name ?? "",
      description: category?.description ?? "",
      parent_id: category?.parent?.id ?? "",
      is_active: category?.is_active ?? true,
    },
  });
  const { errors, isSubmitting } = form.formState;
  // A category cannot be its own parent (deeper cycles are rejected by the API).
  const parents = categories.data?.filter((option) => option.id !== category?.id && (option.is_active || option.id === category?.parent?.id)) ?? [];

  const onSubmit = form.handleSubmit(async (values) => {
    const payload = { ...values, description: emptyToNull(values.description), parent_id: emptyToNull(values.parent_id) };
    try {
      const response = isCreate
        ? await api.post<ApiItem<ProductCategory>>("/product-categories", payload, { idempotencyKey })
        : await api.put<ApiItem<ProductCategory>>(`/product-categories/${category.id}`, payload);
      toast.success(response.message ?? "Saved.");
      void queryClient.invalidateQueries({ queryKey: ["product-categories"] });
      void queryClient.invalidateQueries({ queryKey: ["products"] });
      onClose();
    } catch (error) {
      applyApiErrors(error, form.setError, ["code", "name", "description", "parent_id", "is_active"]);
    }
  });

  return (
    <Dialog
      open
      onClose={onClose}
      title={isCreate ? "New category" : `Edit ${category.name}`}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" form="category-form" loading={isSubmitting}>{isCreate ? "Create" : "Save changes"}</Button>
        </>
      }
    >
      <form id="category-form" onSubmit={onSubmit} noValidate className="grid gap-4 sm:grid-cols-2">
        <Field label="Code" required error={errors.code?.message}>
          {(props) => <Input {...props} className="font-mono uppercase" {...form.register("code")} />}
        </Field>
        <Field label="Name" required error={errors.name?.message}>
          {(props) => <Input {...props} {...form.register("name")} />}
        </Field>
        <Field label="Parent category" className="sm:col-span-2" error={errors.parent_id?.message}>
          {(props) => (
            <Select {...props} {...form.register("parent_id")}>
              <option value="">Top level</option>
              {parents.map((option) => <option key={option.id} value={option.id}>{option.name}</option>)}
            </Select>
          )}
        </Field>
        <Field label="Description" className="sm:col-span-2" error={errors.description?.message}>
          {(props) => <Input {...props} {...form.register("description")} />}
        </Field>
        <label className="flex items-center gap-2 text-sm sm:col-span-2">
          <Checkbox {...form.register("is_active")} />
          Active (offered when creating products)
        </label>
      </form>
    </Dialog>
  );
}

const unitSchema = z.object({
  code: z.string().trim().toUpperCase().regex(/^[A-Z0-9]{1,10}$/, "1-10 letters or digits."),
  name: z.string().trim().min(1, "Enter a name.").max(50),
  allows_decimal: z.boolean(),
  is_active: z.boolean(),
});
type UnitValues = z.infer<typeof unitSchema>;

export function UnitFormDialog({ unit, onClose }: { unit: UnitOfMeasure | null; onClose: () => void }) {
  const isCreate = unit === null;
  const queryClient = useQueryClient();
  const [idempotencyKey] = useState(newIdempotencyKey);
  const form = useForm<UnitValues>({
    resolver: zodResolver(unitSchema),
    defaultValues: {
      code: unit?.code ?? "",
      name: unit?.name ?? "",
      allows_decimal: unit?.allows_decimal ?? false,
      is_active: unit?.is_active ?? true,
    },
  });
  const { errors, isSubmitting } = form.formState;

  const onSubmit = form.handleSubmit(async (values) => {
    try {
      const response = isCreate
        ? await api.post<ApiItem<UnitOfMeasure>>("/units-of-measure", values, { idempotencyKey })
        : await api.put<ApiItem<UnitOfMeasure>>(`/units-of-measure/${unit.id}`, values);
      toast.success(response.message ?? "Saved.");
      void queryClient.invalidateQueries({ queryKey: ["units-of-measure"] });
      void queryClient.invalidateQueries({ queryKey: ["products"] });
      onClose();
    } catch (error) {
      applyApiErrors(error, form.setError, ["code", "name", "allows_decimal", "is_active"]);
    }
  });

  return (
    <Dialog
      open
      onClose={onClose}
      title={isCreate ? "New unit of measure" : `Edit ${unit.name}`}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" form="unit-form" loading={isSubmitting}>{isCreate ? "Create" : "Save changes"}</Button>
        </>
      }
    >
      <form id="unit-form" onSubmit={onSubmit} noValidate className="grid gap-4 sm:grid-cols-2">
        <Field label="Code" required error={errors.code?.message}>
          {(props) => <Input {...props} className="font-mono uppercase" {...form.register("code")} />}
        </Field>
        <Field label="Name" required error={errors.name?.message}>
          {(props) => <Input {...props} {...form.register("name")} />}
        </Field>
        <label className="flex items-center gap-2 text-sm sm:col-span-2">
          <Checkbox {...form.register("allows_decimal")} />
          Allows decimal quantities (e.g. litres, kilograms)
        </label>
        <label className="flex items-center gap-2 text-sm sm:col-span-2">
          <Checkbox {...form.register("is_active")} />
          Active
        </label>
      </form>
    </Dialog>
  );
}
