"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useForm } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { Button } from "@/components/ui/button";
import { Field, Input } from "@/components/ui/form-controls";
import { api } from "@/lib/api/client";
import { useAuth } from "@/lib/auth/auth-context";
import { applyApiErrors, PASSWORD_HINT, passwordSchema } from "@/lib/forms";

const schema = z
  .object({
    current_password: z.string().min(1, "Enter your current password."),
    password: passwordSchema,
    password_confirmation: z.string(),
  })
  .refine((values) => values.password === values.password_confirmation, {
    message: "Passwords do not match.",
    path: ["password_confirmation"],
  })
  .refine((values) => values.password !== values.current_password, {
    message: "Choose a password different from the current one.",
    path: ["password"],
  });
type Values = z.infer<typeof schema>;

export function ChangePasswordForm({ onDone, submitLabel = "Change password" }: { onDone?: () => void; submitLabel?: string }) {
  const { refresh } = useAuth();
  const form = useForm<Values>({
    resolver: zodResolver(schema),
    defaultValues: { current_password: "", password: "", password_confirmation: "" },
  });
  const { errors, isSubmitting } = form.formState;

  const onSubmit = form.handleSubmit(async (values) => {
    try {
      const response = await api.put<{ message: string }>("/profile/password", values);
      toast.success(response.message);
      form.reset();
      await refresh();
      onDone?.();
    } catch (error) {
      applyApiErrors(error, form.setError, ["current_password", "password", "password_confirmation"]);
    }
  });

  return (
    <form onSubmit={onSubmit} noValidate className="space-y-4">
      <Field label="Current password" error={errors.current_password?.message}>
        {(props) => <Input {...props} type="password" autoComplete="current-password" {...form.register("current_password")} />}
      </Field>
      <Field label="New password" hint={PASSWORD_HINT} error={errors.password?.message}>
        {(props) => <Input {...props} type="password" autoComplete="new-password" {...form.register("password")} />}
      </Field>
      <Field label="Confirm new password" error={errors.password_confirmation?.message}>
        {(props) => <Input {...props} type="password" autoComplete="new-password" {...form.register("password_confirmation")} />}
      </Field>
      <Button type="submit" loading={isSubmitting}>{submitLabel}</Button>
    </form>
  );
}
