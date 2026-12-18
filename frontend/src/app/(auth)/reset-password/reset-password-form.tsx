"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { useForm } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { Button } from "@/components/ui/button";
import { Field, Input } from "@/components/ui/form-controls";
import { api } from "@/lib/api/client";
import { applyApiErrors, PASSWORD_HINT, passwordSchema } from "@/lib/forms";

const schema = z
  .object({ password: passwordSchema, password_confirmation: z.string() })
  .refine((values) => values.password === values.password_confirmation, {
    message: "Passwords do not match.",
    path: ["password_confirmation"],
  });
type Values = z.infer<typeof schema>;

export function ResetPasswordForm() {
  const searchParams = useSearchParams();
  const router = useRouter();
  const token = searchParams.get("token") ?? "";
  const email = searchParams.get("email") ?? "";
  const form = useForm<Values>({ resolver: zodResolver(schema), defaultValues: { password: "", password_confirmation: "" } });
  const { errors, isSubmitting } = form.formState;

  if (!token || !email) {
    return (
      <div className="space-y-4 text-sm">
        <p role="alert" className="text-danger">This reset link is incomplete. Request a new one.</p>
        <Link href="/forgot-password" className="font-medium text-primary hover:underline">Request a new link</Link>
      </div>
    );
  }

  const onSubmit = form.handleSubmit(async (values) => {
    try {
      const response = await api.post<{ message: string }>("/auth/reset-password", { ...values, token, email });
      toast.success(response.message);
      router.replace("/login");
    } catch (error) {
      // Token/email problems come back on "email".
      applyApiErrors(error, form.setError, ["password", "password_confirmation"]);
    }
  });

  return (
    <form onSubmit={onSubmit} noValidate className="space-y-4">
      <p className="text-sm text-muted">
        Account: <span className="font-medium text-ink">{email}</span>
      </p>
      <Field label="New password" hint={PASSWORD_HINT} error={errors.password?.message}>
        {(props) => <Input {...props} type="password" autoComplete="new-password" autoFocus {...form.register("password")} />}
      </Field>
      <Field label="Confirm new password" error={errors.password_confirmation?.message}>
        {(props) => <Input {...props} type="password" autoComplete="new-password" {...form.register("password_confirmation")} />}
      </Field>
      <Button type="submit" className="w-full" loading={isSubmitting}>Reset password</Button>
    </form>
  );
}
