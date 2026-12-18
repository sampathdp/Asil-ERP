"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { CheckCircle2 } from "lucide-react";
import Link from "next/link";
import { useState } from "react";
import { useForm } from "react-hook-form";
import { z } from "zod";
import { Button } from "@/components/ui/button";
import { Field, Input } from "@/components/ui/form-controls";
import { api } from "@/lib/api/client";
import { applyApiErrors } from "@/lib/forms";

const schema = z.object({ email: z.email("Enter a valid email address.") });
type Values = z.infer<typeof schema>;

export function ForgotPasswordForm() {
  const [sentMessage, setSentMessage] = useState<string | null>(null);
  const form = useForm<Values>({ resolver: zodResolver(schema), defaultValues: { email: "" } });
  const { errors, isSubmitting } = form.formState;

  const onSubmit = form.handleSubmit(async (values) => {
    try {
      const response = await api.post<{ message: string }>("/auth/forgot-password", values);
      setSentMessage(response.message);
    } catch (error) {
      applyApiErrors(error, form.setError, ["email"]);
    }
  });

  if (sentMessage) {
    return (
      <div className="space-y-4 text-center">
        <CheckCircle2 className="mx-auto size-10 text-success" aria-hidden />
        <p className="text-sm text-ink-soft" role="status">{sentMessage}</p>
        <Link href="/login" className="text-sm font-medium text-primary hover:underline">Back to sign in</Link>
      </div>
    );
  }

  return (
    <form onSubmit={onSubmit} noValidate className="space-y-4">
      <Field label="Email" error={errors.email?.message}>
        {(props) => <Input {...props} type="email" autoComplete="email" autoFocus {...form.register("email")} />}
      </Field>
      <Button type="submit" className="w-full" loading={isSubmitting}>Send reset link</Button>
      <p className="text-center text-sm">
        <Link href="/login" className="font-medium text-primary hover:underline">Back to sign in</Link>
      </p>
    </form>
  );
}
