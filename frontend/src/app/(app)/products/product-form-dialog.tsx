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
import type { ApiItem, Product } from "@/lib/api/types";
import { applyApiErrors, emptyToNull } from "@/lib/forms";
import { useCategoryOptions, useUnitOptions } from "@/lib/hooks/use-options";

const schema = z.object({
  part_number: z
    .string()
    .trim()
    .toUpperCase()
    .min(1, "Enter the part number.")
    .max(60)
    .regex(/^[A-Z0-9][A-Z0-9\-./\s]*$/, "Letters, digits, spaces and - . / only."),
  description: z.string().trim().min(1, "Enter a description.").max(255),
  details: z.string().max(5000),
  category_id: z.string(),
  unit_of_measure_id: z.string().min(1, "Choose a unit."),
  barcode: z.union([z.literal(""), z.string().trim().max(64).regex(/^[\x21-\x7E]+$/, "Printable characters without spaces.")]),
});
type Values = z.infer<typeof schema>;

const fields = ["part_number", "description", "details", "category_id", "unit_of_measure_id", "barcode"] as const;

export function ProductFormDialog({ product, onClose }: { product: Product | null; onClose: () => void }) {
  const isCreate = product === null;
  const router = useRouter();
  const queryClient = useQueryClient();
  const units = useUnitOptions();
  const categories = useCategoryOptions();
  const [idempotencyKey] = useState(newIdempotencyKey);

  const form = useForm<Values>({
    resolver: zodResolver(schema),
    defaultValues: {
      part_number: product?.part_number ?? "",
      description: product?.description ?? "",
      details: product?.details ?? "",
      category_id: product?.category?.id ?? "",
      unit_of_measure_id: product?.unit?.id ?? "",
      barcode: product?.barcode ?? "",
    },
  });
  const { errors, isSubmitting } = form.formState;

  // Inactive units/categories are only offered when the product already uses them.
  const unitOptions = units.data?.filter((unit) => unit.is_active || unit.id === product?.unit?.id) ?? [];
  const categoryOptions = categories.data?.filter((category) => category.is_active || category.id === product?.category?.id) ?? [];

  const onSubmit = form.handleSubmit(async (values) => {
    const payload = {
      part_number: values.part_number,
      description: values.description,
      details: emptyToNull(values.details),
      category_id: emptyToNull(values.category_id),
      unit_of_measure_id: values.unit_of_measure_id,
      barcode: emptyToNull(values.barcode),
    };
    try {
      const response = isCreate
        ? await api.post<ApiItem<Product>>("/products", payload, { idempotencyKey })
        : await api.put<ApiItem<Product>>(`/products/${product.id}`, payload);
      toast.success(response.message ?? "Saved.");
      void queryClient.invalidateQueries({ queryKey: ["products"] });
      void queryClient.invalidateQueries({ queryKey: ["price-list"] });
      onClose();
      if (isCreate) router.push(`/products/${response.data.id}`);
    } catch (error) {
      applyApiErrors(error, form.setError, fields);
    }
  });

  return (
    <Dialog
      open
      onClose={onClose}
      size="lg"
      title={isCreate ? "New product" : `Edit ${product.part_number}`}
      description="Part numbers are unique ignoring spaces, dashes, dots and slashes (ABC-123 = ABC 123)."
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" form="product-form" loading={isSubmitting}>{isCreate ? "Create product" : "Save changes"}</Button>
        </>
      }
    >
      <form id="product-form" onSubmit={onSubmit} noValidate className="grid gap-4 sm:grid-cols-2">
        <Field label="Part number" required error={errors.part_number?.message}>
          {(props) => <Input {...props} className="font-mono uppercase" autoComplete="off" {...form.register("part_number")} />}
        </Field>
        <Field label="Barcode / QR value" error={errors.barcode?.message}>
          {(props) => <Input {...props} className="font-mono" autoComplete="off" {...form.register("barcode")} />}
        </Field>
        <Field label="Description" required className="sm:col-span-2" error={errors.description?.message}>
          {(props) => <Input {...props} {...form.register("description")} />}
        </Field>
        <Field label="Unit of measure" required error={errors.unit_of_measure_id?.message}>
          {(props) => (
            <Select {...props} {...form.register("unit_of_measure_id")}>
              <option value="">Choose…</option>
              {unitOptions.map((unit) => <option key={unit.id} value={unit.id}>{unit.name} ({unit.code})</option>)}
            </Select>
          )}
        </Field>
        <Field label="Category" error={errors.category_id?.message}>
          {(props) => (
            <Select {...props} {...form.register("category_id")}>
              <option value="">No category</option>
              {categoryOptions.map((category) => <option key={category.id} value={category.id}>{category.name}</option>)}
            </Select>
          )}
        </Field>
        <Field label="Details" hint="Fitment, specifications, notes." className="sm:col-span-2" error={errors.details?.message}>
          {(props) => <Textarea {...props} rows={4} {...form.register("details")} />}
        </Field>
      </form>
    </Dialog>
  );
}
